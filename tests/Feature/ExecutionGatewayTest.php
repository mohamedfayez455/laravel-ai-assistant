<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Audit\Events\ToolExecuted;
use MohamedFayez\AiAssistant\Execution\Exceptions\RouteMismatch;
use MohamedFayez\AiAssistant\Execution\ExecutionGateway;
use MohamedFayez\AiAssistant\Execution\ExecutionScope;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Tests\GatewayShopTestCase;

/**
 * Acceptance tests: real tools published from the GatewayShop fixture, run
 * through the host's own kernel, middleware, bindings and policies.
 */
final class ExecutionGatewayTest extends GatewayShopTestCase
{
    public static int $dispatches = 0;

    public static int $terminations = 0;

    protected function setUp(): void
    {
        parent::setUp();

        self::$dispatches = 0;
        self::$terminations = 0;
        $this->app->make(Kernel::class)->pushMiddleware(CountingMiddleware::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function data(string $tool, array $args, $ctx = null): array
    {
        $result = $this->execute($tool, $args, $ctx ?? GuardAuthContext::for($this->alice));
        self::assertTrue($result->ok, $tool.' -> '.$result->status.' '.$result->message);

        return $result->data;
    }

    public function test_owner_reads_own_order_and_secret_is_redacted(): void
    {
        $result = $this->execute('order_get', ['order' => $this->aliceOrder->id], GuardAuthContext::for($this->alice));

        self::assertTrue($result->ok);
        self::assertSame('ok', $result->status);
        self::assertSame(200, $result->httpStatus);
        self::assertSame($this->aliceOrder->id, $result->data['data']['id']);
        self::assertSame('[redacted]', $result->data['data']['secret']);
        self::assertStringNotContainsString('alice-secret', json_encode($result->toArray()));
        self::assertFalse($result->truncated);
    }

    public function test_another_users_order_is_denied_by_the_hosts_own_policy(): void
    {
        $checks = [];
        Gate::after(function ($user, $ability, $result, $arguments) use (&$checks): void {
            $checks[] = [$user->getAuthIdentifier(), $ability, $result];
        });

        $result = $this->execute('order_get', ['order' => $this->bobOrder->id], GuardAuthContext::for($this->alice));

        self::assertFalse($result->ok);
        self::assertSame('forbidden', $result->status);
        self::assertSame(403, $result->httpStatus);
        // The denial came from OrderPolicy::view, run by the host for Alice.
        self::assertContains([$this->alice->id, 'view', false], $checks);
        self::assertStringNotContainsString('bob-secret', json_encode($result->toArray()));
        self::assertSame(1, self::$dispatches);
    }

    public function test_index_returns_only_the_callers_rows(): void
    {
        $alice = $this->data('order_list', []);
        $bob = $this->data('order_list', [], GuardAuthContext::for($this->bob));

        self::assertCount(2, $alice);
        self::assertSame([$this->alice->id], array_values(array_unique(array_column($alice, 'user_id'))));
        self::assertCount(1, $bob);
        self::assertSame($this->bob->id, $bob[0]['user_id']);
    }

    public function test_query_arguments_reach_the_host(): void
    {
        $rows = $this->data('order_list', ['status' => 'closed']);

        self::assertCount(1, $rows);
        self::assertSame('closed', $rows[0]['status']);
    }

    public function test_unknown_resource_is_not_found(): void
    {
        $result = $this->execute('order_get', ['order' => 99999], GuardAuthContext::for($this->alice));

        self::assertSame('not_found', $result->status);
        self::assertSame(404, $result->httpStatus);
    }

    public function test_slug_bound_invokable_and_other_published_routes_work(): void
    {
        $whoami = $this->data('whoami', []);
        self::assertSame($this->alice->id, $whoami['id']);

        $this->app['db']->table('posts')->insert(['user_id' => $this->alice->id, 'slug' => 'hello-world', 'title' => 'Hello', 'created_at' => now(), 'updated_at' => now()]);
        $post = $this->data('post_get', ['post' => 'hello-world']);
        self::assertSame('Hello', $post['title']);

        $other = $this->execute('post_get', ['post' => 'hello-world'], GuardAuthContext::for($this->bob));
        self::assertSame('forbidden', $other->status);
    }

    public function test_view_response_is_unsupported(): void
    {
        $result = $this->execute('order_invoice', ['order' => (string) $this->aliceOrder->id], GuardAuthContext::for($this->alice));

        self::assertFalse($result->ok);
        self::assertSame('unsupported_response', $result->status);
        self::assertNull($result->data);
        self::assertStringNotContainsString('Invoice', json_encode($result->toArray()));
    }

    public function test_redirect_is_reported_and_not_followed(): void
    {
        $this->addTools($this->handTool('legacy', 'legacy/orders', [], ['action' => 'Fixtures\\GatewayShop\\Http\\Controllers\\OrderController@legacy']));

        $result = $this->execute('legacy', [], GuardAuthContext::for($this->alice));

        self::assertSame('redirect', $result->status);
        self::assertSame(302, $result->httpStatus);
        self::assertFalse($result->ok);
    }

    public function test_throttled_route_is_rate_limited_on_the_third_call(): void
    {
        $statuses = [];
        for ($i = 0; $i < 3; $i++) {
            $statuses[] = $this->execute('report_summary', [], GuardAuthContext::for($this->alice))->status;
        }

        self::assertSame(['ok', 'ok', 'rate_limited'], $statuses);
        // The quota is per user: Bob is unaffected.
        self::assertSame('ok', $this->execute('report_summary', [], GuardAuthContext::for($this->bob))->status);
    }

    public function test_5xx_body_is_never_returned(): void
    {
        $this->addRoute('__t/boom', static function (): void {
            throw new \RuntimeException('SQLSTATE password=hunter2 at /var/www/secret.php');
        });
        $this->addTools($this->handTool('boom', '__t/boom'));

        $result = $this->execute('boom', [], GuardAuthContext::for($this->alice));

        self::assertSame('server_error', $result->status);
        self::assertSame(500, $result->httpStatus);
        self::assertNull($result->message);
        self::assertNull($result->data);
        self::assertStringNotContainsString('hunter2', json_encode($result->toArray()));
        self::assertStringNotContainsString('secret.php', json_encode($result->toArray()));
    }

    public function test_a_5xx_with_a_json_body_is_not_forwarded_either(): void
    {
        $this->addRoute('__t/five', static fn () => response()->json(['message' => 'leak', 'trace' => ['x']], 503));
        $this->addTools($this->handTool('five', '__t/five'));

        $result = $this->execute('five', [], GuardAuthContext::for($this->alice));

        self::assertSame('server_error', $result->status);
        self::assertStringNotContainsString('leak', json_encode($result->toArray()));
    }

    public function test_nested_sensitive_keys_are_redacted(): void
    {
        $this->addRoute('__t/nested', static fn () => response()->json([
            'user' => ['name' => 'A', 'Password' => 'p1', 'profile' => ['API_TOKEN' => 't1', 'bio' => 'ok']],
            'items' => [['id' => 1, 'secret' => 's1'], ['id' => 2, 'client_secret' => 's2', 'refresh_token' => 'r']],
            'two_factor_recovery_codes' => ['a', 'b'],
            'remember_token' => 'x',
            'password_confirmation' => 'y',
            'access_token' => 'z',
            'token' => 'w',
        ]));
        $this->addTools($this->handTool('nested', '__t/nested'));

        $result = $this->execute('nested', [], GuardAuthContext::for($this->alice));
        $json = json_encode($result->data);

        self::assertTrue($result->ok);
        foreach (['p1', 't1', 's1', 's2', '"r"', '"x"', '"y"', '"z"', '"w"', '"a"'] as $leak) {
            self::assertStringNotContainsString($leak, $json, $leak);
        }
        self::assertSame('[redacted]', $result->data['user']['Password']);
        self::assertSame('[redacted]', $result->data['user']['profile']['API_TOKEN']);
        self::assertSame('ok', $result->data['user']['profile']['bio']);
        self::assertSame('[redacted]', $result->data['items'][1]['client_secret']);
        self::assertSame(2, $result->data['items'][1]['id']);
        self::assertSame('[redacted]', $result->data['two_factor_recovery_codes']);
    }

    public function test_oversized_responses_are_truncated_and_flagged(): void
    {
        $this->addRoute('__t/big', static fn () => response()->json(['rows' => array_fill(0, 2000, ['id' => 1, 'name' => 'row of data é'])]));
        $this->addTools($this->handTool('big', '__t/big'));

        $result = $this->execute('big', [], GuardAuthContext::for($this->alice));

        self::assertTrue($result->ok);
        self::assertTrue($result->truncated);
        self::assertIsString($result->data);
        self::assertLessThanOrEqual(32768, strlen($result->data));
        self::assertGreaterThan(30000, strlen($result->data));
        self::assertTrue(mb_check_encoding($result->data, 'UTF-8'));
        self::assertTrue($result->toArray()['truncated']);

        config()->set('ai-assistant.execution.max_response_bytes', 10000);
        $small = $this->execute('big', [], GuardAuthContext::for($this->alice));
        self::assertTrue($small->truncated);
        self::assertLessThanOrEqual(10000, strlen($small->data));

        // Far above the cap (> 8x): refused without being decoded.
        config()->set('ai-assistant.execution.max_response_bytes', 100);
        $huge = $this->execute('big', [], GuardAuthContext::for($this->alice));
        self::assertSame('response_too_large', $huge->status);
        self::assertFalse($huge->ok);
        self::assertNull($huge->data);

        // A small response is not flagged.
        config()->set('ai-assistant.execution.max_response_bytes', 32768);
        self::assertFalse($this->execute('whoami', [], GuardAuthContext::for($this->alice))->truncated);
    }

    public function test_validation_error_from_the_host_is_returned_with_errors(): void
    {
        $this->addRoute('__t/invalid', static fn () => response()->json(['message' => 'The given data was invalid.', 'errors' => ['page' => ['bad'], 'password' => ['x']]], 422));
        $this->addTools($this->handTool('invalid', '__t/invalid'));

        $result = $this->execute('invalid', [], GuardAuthContext::for($this->alice));

        self::assertSame('validation_error', $result->status);
        self::assertSame(['page' => ['bad'], 'password' => ['[redacted]']], $result->errors);
    }

    public function test_host_and_client_ip_come_from_the_outer_request(): void
    {
        $this->addRoute('__t/where', static fn (Request $r) => response()->json(['host' => $r->getHost(), 'ip' => $r->ip(), 'ua' => $r->userAgent(), 'method' => $r->method(), 'ajax' => $r->ajax(), 'lang' => $r->header('Accept-Language'), 'cookie' => $r->header('Cookie')]));
        $this->addRoute('__t/outer', function () {
            return response()->json($this->execute('where', [], GuardAuthContext::current())->toArray());
        });
        $this->addTools($this->handTool('where', '__t/where'));

        $response = $this->actingAs($this->alice)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeaders(['Accept-Language' => 'fr', 'Cookie' => 'x=1'])
            ->getJson('http://tenant1.example.com/__t/outer');

        $response->assertOk();
        $data = $response->json('data');
        self::assertSame('tenant1.example.com', $data['host']);
        self::assertSame('203.0.113.9', $data['ip']);
        self::assertSame('laravel-ai-assistant', $data['ua']);
        self::assertSame('GET', $data['method']);
        self::assertTrue($data['ajax']);
        self::assertSame('fr', $data['lang']);
        self::assertNull($data['cookie']);
    }

    public function test_without_an_outer_request_app_url_is_used(): void
    {
        $this->addRoute('__t/where', static fn (Request $r) => response()->json(['host' => $r->getHost(), 'ip' => $r->ip()]));
        $this->addTools($this->handTool('where', '__t/where'));

        $data = $this->data('where', []);

        self::assertSame('shop.test', $data['host']);
        self::assertSame('127.0.0.1', $data['ip']);
    }

    // ---- shadowing -------------------------------------------------------------------------

    public function test_a_value_that_would_hit_a_shadowing_route_is_refused_before_dispatch(): void
    {
        // Same action as orders.show but an unconstrained parameter, so "export" passes validation.
        $show = new RoutingRoute(['GET'], 'orders/{order}', []);
        $tool = $this->handTool('show_any', 'orders/{order}', [
            'properties' => ['order' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$']],
            'required' => ['order'],
        ], ['action' => 'Fixtures\\GatewayShop\\Http\\Controllers\\OrderController@show', 'path_params' => ['order']]);
        $this->addTools($tool);
        unset($show);

        $result = $this->execute('show_any', ['order' => 'export'], GuardAuthContext::for($this->alice));

        self::assertSame('route_mismatch', $result->status);
        self::assertSame(0, self::$dispatches, 'nothing may be dispatched for a shadowed value');

        // A normal value still reaches the bound route.
        self::assertSame('ok', $this->execute('show_any', ['order' => (string) $this->aliceOrder->id], GuardAuthContext::for($this->alice))->status);

        // The published, integer-constrained tool refuses the value at validation.
        $constrained = $this->execute('order_get', ['order' => 'export'], GuardAuthContext::for($this->alice));
        self::assertSame('invalid_arguments', $constrained->status);
    }

    public function test_the_route_matched_backstop_catches_a_global_middleware_that_rewrites_the_path(): void
    {
        RewritingMiddleware::$to = '/orders/export';
        $this->app->make(Kernel::class)->pushMiddleware(RewritingMiddleware::class);

        $result = $this->execute('order_get', ['order' => $this->aliceOrder->id], GuardAuthContext::for($this->alice));

        self::assertSame('route_mismatch', $result->status);
        self::assertFalse($result->ok);
        self::assertNull($result->data);
        self::assertNull($this->app->make(ExecutionScope::class)->expectedRoute(), 'scope is reset');
    }

    public function test_the_backstop_listener_ignores_other_requests_and_idle_state(): void
    {
        $scope = $this->app->make(ExecutionScope::class);
        $route = new RoutingRoute(['GET'], 'orders/export', ['uses' => 'A@b']);
        $other = Request::create('/x');

        $scope->onRouteMatched(new RouteMatched($route, $other));

        $sub = Request::create('/y');
        $scope->expectRoute($sub, ['action' => 'Z@z', 'uri' => 'z']);
        $scope->onRouteMatched(new RouteMatched($route, $other));
        self::assertFalse($scope->mismatched());

        try {
            $scope->onRouteMatched(new RouteMatched($route, $sub));
            self::fail('Expected RouteMismatch');
        } catch (RouteMismatch) {
            self::assertTrue($scope->mismatched());
        }

        $scope->clear();
        self::assertNull($scope->expectedRoute());
        $scope->onRouteMatched(new RouteMatched($route, $sub));
    }

    // ---- recursion, kill switch, manifest, identity ---------------------------------------

    public function test_recursion_is_refused(): void
    {
        $this->addRoute('__t/recurse', function () {
            $inner = $this->execute('order_list', [], GuardAuthContext::current());

            return response()->json($inner->toArray() + ['inner' => true]);
        });
        $this->addTools($this->handTool('recurse', '__t/recurse'));

        $result = $this->execute('recurse', [], GuardAuthContext::for($this->alice));

        self::assertTrue($result->ok);
        self::assertSame('recursive_execution', $result->data['status']);
        self::assertFalse($result->data['ok']);
        // Only the outer tool call was dispatched.
        self::assertSame(1, self::$dispatches);
        self::assertSame(0, $this->app->make(ExecutionScope::class)->depth());

        $scope = $this->app->make(ExecutionScope::class);
        $scope->enter();
        try {
            self::assertSame('recursive_execution', $this->execute('order_list', [], GuardAuthContext::for($this->alice))->status);
        } finally {
            $scope->leave();
        }
    }

    public function test_the_kill_switches_work_without_republishing(): void
    {
        config()->set('ai-assistant.tools.exclude', ['order.*']);
        self::assertSame('unknown_tool', $this->execute('order_get', ['order' => $this->aliceOrder->id], GuardAuthContext::for($this->alice))->status);
        self::assertSame('ok', $this->execute('whoami', [], GuardAuthContext::for($this->alice))->status);

        config()->set('ai-assistant.tools.exclude', []);
        config()->set('ai-assistant.execution.enabled', false);
        self::$dispatches = 0;
        $result = $this->execute('whoami', [], GuardAuthContext::for($this->alice));
        self::assertSame('disabled', $result->status);
        self::assertSame(0, self::$dispatches);
    }

    public function test_unknown_tools_never_reach_the_router(): void
    {
        foreach (['nope', 'POST /orders', '../x', '', 'order_create', 'order_delete', 'order_everyone'] as $name) {
            self::assertSame('unknown_tool', $this->execute($name, [], GuardAuthContext::for($this->alice))->status, $name);
        }

        self::assertSame(0, self::$dispatches);
    }

    public function test_a_tampered_or_missing_manifest_is_refused(): void
    {
        $path = (string) config('ai-assistant.tools.manifest_path');
        $data = json_decode((string) file_get_contents($path), true);
        $data['tools'][0]['binding']['uri'] = 'admin/everything';
        file_put_contents($path, json_encode($data));

        $result = $this->execute('whoami', [], GuardAuthContext::for($this->alice));
        self::assertSame('manifest_invalid', $result->status);
        self::assertFalse($result->ok);

        unlink($path);
        self::assertSame('manifest_invalid', $this->execute('whoami', [], GuardAuthContext::for($this->alice))->status);
        self::assertSame(0, self::$dispatches);
    }

    public function test_a_guest_is_unauthenticated_and_nothing_is_dispatched(): void
    {
        $this->addRoute('__t/guest', function () {
            return response()->json($this->execute('order_list', [], GuardAuthContext::current())->toArray());
        }, 'web');

        $response = $this->getJson('/__t/guest');

        $response->assertOk();
        self::assertSame('unauthenticated', $response->json('status'));
        self::assertFalse($response->json('ok'));
        self::assertSame(1, self::$dispatches, 'only the outer request');

        $cli = $this->execute('order_list', [], GuardAuthContext::current());
        self::assertSame('unauthenticated', $cli->status);
    }

    public function test_a_user_on_the_wrong_guard_is_unauthenticated_by_the_host(): void
    {
        // The route needs auth:admin; the context only authenticates the web guard.
        $result = $this->execute('admin_order_list', [], GuardAuthContext::for($this->alice, 'web'));

        self::assertSame('unauthenticated', $result->status);
        self::assertSame(401, $result->httpStatus);
    }

    public function test_admin_guard_route_runs_as_the_context_user(): void
    {
        $alice = $this->data('admin_order_list', [], GuardAuthContext::for($this->alice, 'admin'));
        $bob = $this->data('admin_order_list', [], GuardAuthContext::for($this->bob, 'admin'));

        self::assertSame([$this->alice->id], array_values(array_unique(array_column($alice, 'user_id'))));
        self::assertSame([$this->bob->id], array_values(array_unique(array_column($bob, 'user_id'))));
        // The admin guard keeps no user afterwards and the default guard is unchanged.
        self::assertFalse(Auth::guard('admin')->hasUser());
        self::assertSame('web', Auth::getDefaultDriver());
    }

    public function test_token_guard_route_runs_as_the_context_user_and_fails_for_the_wrong_one(): void
    {
        $alice = $this->data('api_order_list', [], GuardAuthContext::for($this->alice, 'token'));
        $bob = $this->data('api_order_list', [], GuardAuthContext::for($this->bob, 'token'));

        self::assertSame([$this->alice->id], array_values(array_unique(array_column($alice, 'user_id'))));
        self::assertSame([$this->bob->id], array_values(array_unique(array_column($bob, 'user_id'))));

        // Context on another guard and no credentials: the host says 401.
        self::assertSame('unauthenticated', $this->execute('api_order_list', [], GuardAuthContext::for($this->alice, 'web'))->status);
        self::assertFalse(Auth::guard('token')->hasUser());
    }

    public function test_token_guard_resolves_from_the_authorization_header_given_by_the_context(): void
    {
        $ok = $this->execute('api_order_list', [], GuardAuthContext::for($this->alice, 'web', ['Authorization' => 'Bearer token-bob']));
        self::assertTrue($ok->ok);
        self::assertSame([$this->bob->id], array_values(array_unique(array_column($ok->data, 'user_id'))));

        $bad = $this->execute('api_order_list', [], GuardAuthContext::for($this->alice, 'web', ['Authorization' => 'Bearer nope']));
        self::assertSame('unauthenticated', $bad->status);
    }

    public function test_token_guard_outer_request_forwards_authorization(): void
    {
        Route::middleware('auth:token')->get('__t/token-outer', function () {
            return response()->json($this->execute('api_order_list', [], GuardAuthContext::current())->toArray());
        });

        $response = $this->withHeader('Authorization', 'Bearer token-alice')->getJson('/__t/token-outer');

        $response->assertOk();
        self::assertTrue($response->json('ok'));
        self::assertSame([$this->alice->id], array_values(array_unique(array_column($response->json('data'), 'user_id'))));
    }

    public function test_the_context_user_is_set_without_login_and_no_session_is_written(): void
    {
        $this->execute('order_list', [], GuardAuthContext::for($this->alice));

        self::assertSame([], glob($this->dir.'/sessions/*') ?: []);
        self::assertFalse(Auth::guard('web')->hasUser());
    }

    public function test_the_outer_authorization_header_is_not_forwarded_for_a_different_context_user(): void
    {
        $this->addRoute('__t/auth-echo', static fn (Request $r) => response()->json(['seen' => $r->header('Authorization') ? substr($r->header('Authorization'), 7) : null, 'user' => $r->user('token')?->id]));
        $this->addTools($this->handTool('auth_echo', '__t/auth-echo'));

        $seen = [];
        Route::middleware('auth:token')->get('__t/bob-outer', function () use (&$seen) {
            // Context is Alice, but the outer request is authenticated as Bob via Authorization.
            $seen['alice'] = $this->execute('auth_echo', [], GuardAuthContext::for($this->alice, 'token'))->data;
            $seen['bob'] = $this->execute('auth_echo', [], GuardAuthContext::current())->data;
            $seen['explicit'] = $this->execute('auth_echo', [], GuardAuthContext::for($this->alice, 'token', ['Authorization' => 'Bearer token-alice']))->data;

            return response()->json([]);
        });

        $this->withHeader('Authorization', 'Bearer token-bob')->getJson('/__t/bob-outer')->assertOk();

        self::assertNull($seen['alice']['seen'], "Bob's credentials must not travel with Alice's call");
        self::assertSame($this->alice->id, $seen['alice']['user']);
        self::assertSame('token-bob', $seen['bob']['seen']);
        self::assertSame($this->bob->id, $seen['bob']['user']);
        self::assertSame('token-alice', $seen['explicit']['seen']);
    }

    public function test_remote_addr_is_configurable(): void
    {
        $this->addRoute('__t/ip', static fn (Request $r) => response()->json(['ip' => $r->ip()]));
        $this->addTools($this->handTool('ip', '__t/ip'));

        self::assertSame('127.0.0.1', $this->data('ip', [])['ip']);

        config()->set('ai-assistant.execution.remote_addr', '198.51.100.7');
        self::assertSame('198.51.100.7', $this->data('ip', [])['ip']);
    }

    // ---- invalid input never dispatches ------------------------------------------------------

    public function test_invalid_arguments_are_rejected_before_anything_is_dispatched(): void
    {
        $id = (string) $this->aliceOrder->id;
        $cases = [
            ['order_get', ['order' => '1/2']], ['order_get', ['order' => '../x']], ['order_get', ['order' => '..']],
            ['order_get', ['order' => '1?x=1']], ['order_get', ['order' => '%2F']], ['order_get', ['order' => '1#2']],
            ['order_get', ['order' => $id."\n"]], ['order_get', ['order' => $id."\0"]], ['order_get', ['order' => 'export']],
            ['order_get', ['order' => $id, '_method' => 'DELETE']], ['order_get', ['order' => $id, '_token' => 'x']],
            ['order_get', ['order' => [$id]]], ['order_get', []], ['order_invoice', ['order' => '//evil']],
            ['order_invoice', ['order' => 'http://evil.example/']], ['order_invoice', ['order' => str_repeat('a', 300)]],
            ['order_invoice', ['order' => 'é']], ['order_list', ['status' => "a\r\nHost: evil"]], ['order_list', ['page' => 'x']],
            ['order_list', ['user_id' => 1]], ['order_list', ['filters' => ['a']]], ['whoami', ['x' => 1]],
        ];

        foreach ($cases as [$tool, $args]) {
            $result = $this->execute($tool, $args, GuardAuthContext::for($this->alice));
            self::assertSame('invalid_arguments', $result->status, $tool.' '.json_encode($args));
        }

        self::assertSame(0, self::$dispatches);
    }

    public function test_the_kernel_is_never_terminated(): void
    {
        $this->execute('order_list', [], GuardAuthContext::for($this->alice));

        self::assertSame(1, self::$dispatches);
        self::assertSame(0, self::$terminations);
    }

    // ---- audit ---------------------------------------------------------------------------------

    public function test_every_execution_is_audited_without_the_response_body(): void
    {
        config()->set('ai-assistant.audit.enabled', true);
        config()->set('ai-assistant.audit.channel', 'ai_audit');
        $log = $this->dir.'/audit.log';
        config()->set('logging.channels.ai_audit', ['driver' => 'single', 'path' => $log, 'level' => 'debug']);

        $events = [];
        Event::listen(ToolExecuted::class, function (ToolExecuted $e) use (&$events): void {
            $events[] = $e->record;
        });

        $this->app->make(ExecutionGateway::class)->withChatId('chat-1')->execute('order_get', ['order' => $this->aliceOrder->id], GuardAuthContext::for($this->alice, 'web'));
        $this->execute('order_get', ['order' => $this->bobOrder->id], GuardAuthContext::for($this->alice));
        $this->execute('order_list', ['status' => 'closed'], GuardAuthContext::for($this->alice));
        $this->execute('nope', [], GuardAuthContext::for($this->alice));

        self::assertCount(4, $events);
        $first = $events[0];
        self::assertSame('chat-1', $first['chat_id']);
        self::assertSame($this->alice->id, $first['user_id']);
        self::assertSame('web', $first['guard']);
        self::assertSame('order_get', $first['tool']);
        self::assertSame('order.get', $first['slug']);
        self::assertSame('orders/{order}', $first['path'], 'the route template, not the filled path');
        self::assertSame('ok', $first['status']);
        self::assertSame(200, $first['http_status']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first['manifest_hash']);
        self::assertGreaterThan(0, $first['response_bytes']);
        self::assertFalse($first['truncated']);
        self::assertIsInt($first['duration_ms']);
        self::assertArrayNotHasKey('data', $first);
        self::assertSame('forbidden', $events[1]['status']);
        self::assertSame(['status', 'page', 'since'], $events[2]['query'], 'query argument NAMES only');
        self::assertStringNotContainsString('closed', json_encode($events[2]));
        self::assertSame('unknown_tool', $events[3]['status']);
        self::assertNull($events[3]['slug']);

        $logged = (string) file_get_contents($log);
        self::assertStringContainsString('ai_assistant.tool_executed', $logged);
        self::assertStringContainsString('"tool":"order_get"', $logged);
        self::assertStringNotContainsString('alice-secret', $logged);
        self::assertStringNotContainsString('bob-secret', $logged);
        self::assertStringNotContainsString('[redacted]', $logged);
    }

    public function test_query_values_never_appear_in_the_audit_record(): void
    {
        $captured = null;
        Event::listen(ToolExecuted::class, function (ToolExecuted $e) use (&$captured): void {
            $captured = $e->record;
        });
        $schema = ['properties' => ['token' => ['type' => 'string'], 'q' => ['type' => 'string']], 'required' => []];
        $this->addRoute('__t/echo', static fn () => response()->json([]));
        $this->addTools($this->handTool('echo', '__t/echo', $schema, ['query_params' => ['token', 'q']]));

        $this->execute('echo', ['token' => 'sekrit', 'q' => 'hello'], GuardAuthContext::for($this->alice));

        self::assertSame(['token', 'q'], $captured['query']);
        self::assertStringNotContainsString('sekrit', json_encode($captured));
        self::assertStringNotContainsString('hello', json_encode($captured));
    }

    public function test_a_failing_audit_listener_never_breaks_the_tool_call(): void
    {
        Event::listen(ToolExecuted::class, static function (): void {
            throw new \RuntimeException('listener exploded');
        });

        self::assertSame('ok', $this->execute('whoami', [], GuardAuthContext::for($this->alice))->status);
    }
}

final class CountingMiddleware
{
    public function handle(Request $request, \Closure $next)
    {
        ExecutionGatewayTest::$dispatches++;

        return $next($request);
    }

    public function terminate($request, $response): void
    {
        ExecutionGatewayTest::$terminations++;
    }
}

final class RewritingMiddleware
{
    public static string $to = '/';

    public function handle(Request $request, \Closure $next)
    {
        if ($request->userAgent() === 'laravel-ai-assistant') {
            $request->initialize($request->query->all(), [], [], [], [], array_merge($request->server->all(), ['REQUEST_URI' => self::$to]));
        }

        return $next($request);
    }
}
