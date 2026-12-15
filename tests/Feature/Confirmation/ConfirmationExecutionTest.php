<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Confirmation;

use Fixtures\GatewayShop\Http\Middleware\StrictCsrf;
use Fixtures\GatewayShop\Models\Order;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Tests\ConfirmationTestCase;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;

/**
 * What the host route really receives and how a confirmed write passes the host's own stack (ADR 0013 §5):
 * CSRF (a strict middleware that does not skip itself in tests), the body, the headers, session isolation,
 * and an API write behind a token guard.
 */
final class ConfirmationExecutionTest extends ConfirmationTestCase
{
    /** @var array<string, mixed> */
    private array $seen = [];

    /**
     * Swap the framework's CSRF middleware in the `web` group for one that really verifies in tests.
     */
    private function strictCsrf(): void
    {
        // The kernel copies its middleware groups into the router when it is built.
        $this->app->make(Kernel::class);
        $router = $this->app['router'];
        $bases = array_filter([VerifyCsrfToken::class, 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken', 'Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Orchestra\Testbench\Http\Middleware\VerifyCsrfToken'], 'class_exists');
        $web = [];
        $swapped = false;

        foreach ($router->getMiddlewareGroups()['web'] as $middleware) {
            if (is_string($middleware) && in_array($middleware, $bases, true)) {
                $middleware = StrictCsrf::class;
                $swapped = true;
            }
            $web[] = $middleware;
        }

        self::assertTrue($swapped, 'the web group must contain the CSRF middleware');
        $router->middlewareGroup('web', $web);
    }

    /**
     * A signed-off write tool bound to a closure route that records exactly what it receives.
     */
    private function echoTool(): void
    {
        Route::middleware(['web', 'auth'])->patch('__t/echo/{order}', function ($order) {
            $request = request();
            $this->seen = [
                'method' => $request->method(),
                'content_type' => $request->header('Content-Type'),
                'idempotency_key' => $request->header('Idempotency-Key'),
                'csrf' => $request->header('X-CSRF-TOKEN'),
                'xsrf' => $request->header('X-XSRF-TOKEN'),
                'override' => $request->header('X-HTTP-Method-Override'),
                'all' => $request->all(),
                'json' => $request->json()->all(),
                'query' => $request->query(),
                'method_input' => $request->input('_method'),
                'order' => $order,
                'user' => $request->user()->id,
            ];

            return response()->json(['ok' => true]);
        });

        $schema = ['type' => 'object', 'properties' => ['order' => ['type' => 'integer'], 'note' => ['type' => 'string']], 'required' => ['order'], 'additionalProperties' => false];
        $binding = ['method' => 'PATCH', 'uri' => '__t/echo/{order}', 'route_name' => null, 'action' => 'Closure', 'path_params' => ['order'], 'query_params' => [], 'body_params' => ['note'], 'auth_guards' => []];
        $review = ['source' => 'developer_modified', 'fields' => ['write_signoff'], 'forced' => false, 'write_signoff' => ['reason' => 'Test route that records its input.', 'evidence_digest' => 'sha256:x', 'tests' => false]];
        $this->addTools(new ToolDefinition('t_echo', 't.echo', 'Echo write.', $schema, $binding, $review, 'write', true));
    }

    // ------------------------------------------------------------ the request

    public function test_the_host_route_receives_the_bound_method_a_json_body_of_schema_keys_and_the_confirmation_id(): void
    {
        $this->echoTool();
        $c = $this->mgr()->propose('t_echo', ['order' => '7', 'note' => 'Leave at door'], $this->ctx());

        $outcome = $this->mgr()->confirm($c->id, $this->ctx());

        self::assertSame('executed', $outcome->result->status);
        self::assertSame('PATCH', $this->seen['method'], 'the real method, never a spoofed one');
        self::assertSame('application/json', $this->seen['content_type']);
        self::assertSame($c->id, $this->seen['idempotency_key']);
        self::assertSame(['note' => 'Leave at door'], $this->seen['json']);
        self::assertSame(['note' => 'Leave at door'], $this->seen['all'], 'the path value is not in the body and nothing else is');
        self::assertSame([], $this->seen['query']);
        self::assertNull($this->seen['method_input']);
        self::assertNull($this->seen['override']);
        self::assertSame('7', $this->seen['order']);
        self::assertSame($this->alice->id, $this->seen['user']);
        self::assertNotEmpty($this->seen['csrf']);
    }

    public function test_extra_fields_and_method_smuggling_never_reach_the_host(): void
    {
        $this->echoTool();

        foreach ([['order' => 7, 'note' => 'a', 'user_id' => 2], ['order' => 7, '_method' => 'DELETE'], ['order' => 7, '_token' => 'x'], ['order' => 7, 'is_admin' => true]] as $input) {
            try {
                $this->mgr()->propose('t_echo', $input, $this->ctx());
                self::fail('Smuggled input must be refused.');
            } catch (ConfirmationRefused $e) {
                self::assertSame('invalid_arguments', $e->status);
            }
        }

        self::assertSame([], $this->seen);
        self::assertSame([], $this->mgr()->pending($this->ctx()));
    }

    public function test_a_stored_record_with_extra_fields_is_not_trusted(): void
    {
        $this->echoTool();
        $c = $this->mgr()->propose('t_echo', ['order' => 7, 'note' => 'a'], $this->ctx());
        // Someone with cache access but without APP_KEY adds a field: the MAC no longer matches.
        $key = $this->store()->key($c->id);
        $record = json_decode((string) Cache::get($key), true);
        $record['payload']['user_id'] = 2;
        Cache::put($key, json_encode($record), 600);

        $this->expectException(ConfirmationRefused::class);
        try {
            $this->mgr()->confirm($c->id, $this->ctx());
        } finally {
            self::assertSame([], $this->seen);
        }
    }

    // -------------------------------------------------------------------- CSRF

    public function test_the_strict_csrf_middleware_really_rejects_a_plain_request(): void
    {
        $this->strictCsrf();
        $before = $this->total();

        // Control: the control proves the rest of this class tests something real.
        $this->actingAs($this->alice)->postJson('/shop/counter', [], ['X-Requested-With' => 'XMLHttpRequest'])->assertStatus(419);
        self::assertSame($before, $this->total());
    }

    public function test_the_write_sub_request_passes_csrf_without_any_session_started(): void
    {
        $this->strictCsrf();
        $store = $this->app->make('session.store');
        self::assertNull($store->get('_token'));
        $before = $this->total();
        $c = $this->proposeCounter();

        $outcome = $this->mgr()->confirm($c->id, $this->ctx());

        self::assertSame('executed', $outcome->result->status, 'a console / queue confirm passes the host CSRF check');
        self::assertSame($before + 1, $this->total());
        // The token generated for the sub-request does not survive it.
        self::assertNull($this->app->make('session.store')->get('_token'));
    }

    public function test_the_confirm_endpoint_needs_the_host_csrf_token_and_the_sub_request_does_not(): void
    {
        $this->strictCsrf();
        $id = $this->proposeCounter()->id;
        $before = $this->total();

        // The user's browser request is protected by the host's middleware...
        $this->confirmHttp($id)->assertStatus(419);
        self::assertSame($before, $this->total());
        self::assertSame('pending', $this->store()->read($id)->state);

        // ...and once it carries the token, the package's own sub-request passes too.
        $response = $this->withSession(['_token' => 'tok'])->confirmHttp($id, null, [], ['X-Requested-With' => 'XMLHttpRequest', 'X-CSRF-TOKEN' => 'tok']);
        $response->assertOk()->assertJson(['performed' => 'yes', 'result' => ['status' => 'executed']]);
        self::assertSame($before + 1, $this->total());
    }

    public function test_a_confirm_without_the_ajax_header_is_refused_even_with_a_valid_csrf_token(): void
    {
        $this->strictCsrf();
        $id = $this->proposeCounter()->id;

        $this->withSession(['_token' => 'tok'])->confirmHttp($id, null, [], ['X-CSRF-TOKEN' => 'tok'])->assertStatus(400)->assertJson(['status' => 'header_required']);
        self::assertSame('pending', $this->store()->read($id)->state);
    }

    // --------------------------------------------------------------- isolation

    public function test_confirming_inside_a_web_request_leaves_its_session_untouched(): void
    {
        $this->strictCsrf();
        $id = $this->proposeCounter()->id;
        $report = [];

        Route::middleware(['web', 'auth'])->post('__t/confirm-inside', function () use ($id, &$report) {
            $store = app('session.store');
            $store->flash('notice', 'kept');
            $snapshot = static fn (): array => ['id' => $store->getId(), 'all' => $store->all(), 'token' => $store->token(), 'previous' => $store->previousUrl(), 'started' => $store->isStarted()];
            $before = $snapshot();
            $outcome = AiAssistant::confirmations()->confirm($id, GuardAuthContext::for(request()->user(), 'web'));
            $report = ['before' => $before, 'after' => $snapshot(), 'status' => $outcome->result->status, 'user' => auth()->id(), 'route' => request()->path()];

            return response()->json(['ok' => true]);
        });

        $this->withSession(['_token' => 'tok', 'keep' => 'me'])->actingAs($this->alice)
            ->postJson('/__t/confirm-inside', [], ['X-CSRF-TOKEN' => 'tok'])->assertOk();

        self::assertSame('executed', $report['status']);
        self::assertSame($report['before'], $report['after']);
        self::assertSame('tok', $report['after']['token']);
        self::assertSame($this->alice->id, $report['user']);
        self::assertSame('__t/confirm-inside', $report['route']);
    }

    // ---------------------------------------------------------------- API token

    public function test_an_api_write_behind_a_token_guard_passes_with_the_forwarded_authorization(): void
    {
        $this->strictCsrf();
        $ctx = $this->ctx($this->alice, 'token', ['Authorization' => 'Bearer token-alice']);
        $count = Order::query()->where('user_id', $this->alice->id)->count();

        $c = $this->mgr()->propose('api_shop_order_create', ['total' => '12.5'], $ctx);
        self::assertSame('POST', $c->method);
        self::assertSame('api/shop/orders', $c->path);
        $outcome = $this->mgr()->confirm($c->id, $ctx);

        self::assertSame('executed', $outcome->result->status);
        self::assertSame(201, $outcome->result->httpStatus);
        self::assertSame($count + 1, Order::query()->where('user_id', $this->alice->id)->count());
    }

    public function test_an_api_write_runs_as_the_confirming_user_whatever_token_header_the_context_carries(): void
    {
        $ctx = $this->ctx($this->alice, 'token', ['Authorization' => 'Bearer token-bob']);
        $c = $this->mgr()->propose('api_shop_order_create', ['total' => '1'], $ctx);
        $aliceOrders = Order::query()->where('user_id', $this->alice->id)->count();
        $bobOrders = Order::query()->where('user_id', $this->bob->id)->count();

        $outcome = $this->mgr()->confirm($c->id, $ctx);

        // The context user is set on the guard before the route runs: the write is Alice's, never Bob's.
        self::assertSame('executed', $outcome->result->status);
        self::assertSame($bobOrders, Order::query()->where('user_id', $this->bob->id)->count());
        self::assertSame($aliceOrders + 1, Order::query()->where('user_id', $this->alice->id)->count());
    }
}
