<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Dynamic;

use Fixtures\GatewayShop\Effects\NotifyWarehouse;
use Fixtures\GatewayShop\Effects\NullChannel;
use Fixtures\GatewayShop\Effects\OrderPlaced;
use Fixtures\GatewayShop\Effects\OrderReceipt;
use Fixtures\GatewayShop\Effects\OrderShipped;
use Fixtures\GatewayShop\Models\Order;
use Fixtures\GatewayShop\Policies\OrderPolicy;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Dynamic\Recording\RecordingGuard;
use MohamedFayez\AiAssistant\Dynamic\Recording\TraceRecorder;
use MohamedFayez\AiAssistant\Dynamic\TraceReader;
use MohamedFayez\AiAssistant\Dynamic\TraceWriter;
use MohamedFayez\AiAssistant\Execution\ExecutionGateway;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Tests\Concerns\RunsOrderScenario;
use MohamedFayez\AiAssistant\Tests\GatewayShopTestCase;

final class RecordingTest extends GatewayShopTestCase
{
    use RunsOrderScenario;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('ai-assistant.dynamic.record', true);
        $app['config']->set('ai-assistant.dynamic.trace_path', $this->dir.'/traces');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.mailers.array', ['transport' => 'array']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function records(): array
    {
        $records = [];
        foreach (glob($this->dir.'/traces/trace-*.jsonl') ?: [] as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $records[] = json_decode($line, true);
            }
        }

        return $records;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function requests(?string $uri = null): array
    {
        return array_values(array_filter(
            $this->records(),
            static fn (array $r): bool => $r['type'] === 'request' && ($uri === null || $r['route']['uri'] === $uri),
        ));
    }

    public function test_alice_200_and_bob_403_are_recorded_with_gate_ownership_and_queries(): void
    {
        $id = $this->aliceOrder->id;

        $line = __LINE__ + 1;
        $this->actingAs($this->alice)->get('/orders/'.$id)->assertOk();
        $this->actingAs($this->bob)->get('/orders/'.$id)->assertForbidden();
        $this->actingAs($this->alice)->get('/orders')->assertOk();

        $header = $this->records()[0];
        self::assertSame('header', $header['type']);
        self::assertSame(1, $header['schema_version']);
        self::assertSame('testing', $header['env']);
        self::assertTrue($header['db']['test_database']);

        [$ok, $denied] = $this->requests('orders/{order}');
        self::assertSame(200, $ok['status']);
        self::assertSame(403, $denied['status']);

        self::assertSame(['GET'], $ok['route']['methods']);
        self::assertSame('orders.show', $ok['route']['name']);
        self::assertSame('Fixtures\\GatewayShop\\Http\\Controllers\\OrderController@show', $ok['route']['action']);
        self::assertContains('auth', $ok['route']['middleware']);
        self::assertSame(
            hash_file('sha256', $this->gatewayShopPath().'/app/Http/Controllers/OrderController.php'),
            $ok['route']['action_file_sha256'],
        );

        self::assertSame(['authenticated' => true, 'guard' => 'web'], $ok['actor']);
        self::assertFalse($ok['via_gateway']);
        self::assertFalse($ok['middleware_altered']);
        self::assertSame([], $ok['fakes']);

        self::assertSame([['param' => 'order', 'model' => 'Fixtures\\GatewayShop\\Models\\Order', 'owner_column' => 'user_id', 'owned_by_actor' => true]], $ok['bound']);
        self::assertFalse($denied['bound'][0]['owned_by_actor']);

        self::assertCount(1, $ok['gates']);
        self::assertSame('view', $ok['gates'][0]['ability']);
        self::assertSame('Fixtures\\GatewayShop\\Policies\\OrderPolicy', $ok['gates'][0]['policy']);
        self::assertSame(hash_file('sha256', $this->gatewayShopPath().'/app/Policies/OrderPolicy.php'), $ok['gates'][0]['policy_file_sha256']);
        self::assertSame(['Fixtures\\GatewayShop\\Models\\Order'], $ok['gates'][0]['args']);
        self::assertSame('order', $ok['gates'][0]['on_bound']);
        self::assertTrue($ok['gates'][0]['allowed']);
        self::assertFalse($denied['gates'][0]['allowed']);

        foreach ([$ok, $denied] as $observation) {
            self::assertGreaterThanOrEqual(1, $observation['queries']['select']);
            self::assertSame(0, $observation['queries']['insert'] + $observation['queries']['update'] + $observation['queries']['delete']);
            self::assertContains('orders', $observation['queries']['tables']);
            self::assertSame([], $observation['queries']['writes']);
            self::assertSame(['testing'], $observation['queries']['connections']);
        }

        self::assertSame(self::class, $ok['test']['class']);
        self::assertSame(__FUNCTION__, $ok['test']['method']);
        self::assertSame('tests/Feature/Dynamic/RecordingTest.php', $ok['test']['file']);
        self::assertSame($line, $ok['test']['line']);

        [$index] = $this->requests('orders');
        self::assertSame([], $index['bound']);
        self::assertContains('orders', $index['queries']['actor_bound_tables'], 'orders()->get() binds the caller id');
    }

    public function test_every_written_line_passes_the_reader(): void
    {
        $this->runOrderScenario();

        $set = (new TraceReader)->read($this->dir.'/traces');

        self::assertSame([], $set->rejectedFiles());
        self::assertCount(1, $set->files());
        self::assertSame(0, $set->files()[0]['invalid_lines']);
        self::assertSame(3, $set->counts()['observations']);
    }

    public function test_no_seeded_secret_reaches_a_trace_file(): void
    {
        $hash = bcrypt('hunter2-password');
        $this->alice->forceFill(['password' => $hash])->save();

        $this->runOrderScenario();
        $this->actingAs($this->alice)->get('/orders/'.$this->aliceOrder->id.'?token=token-alice&secret=alice-secret');
        $this->withHeader('Authorization', 'Bearer token-alice')->actingAs($this->alice)->get('/orders');

        $raw = '';
        foreach (glob($this->dir.'/traces/*') ?: [] as $file) {
            $raw .= (string) file_get_contents($file);
        }
        self::assertNotSame('', $raw);

        foreach ([$hash, 'hunter2-password', 'token-alice', 'token-bob', 'alice-secret', 'bob-secret', 'Alice', 'Bob', 'Bearer', 'token='] as $secret) {
            self::assertStringNotContainsString($secret, $raw, 'leaked: '.$secret);
        }
        self::assertStringNotContainsString('orders/'.$this->aliceOrder->id, $raw, 'a URL with an id was written');
        self::assertDoesNotMatchRegularExpression('/\b(?:select|insert|update|delete)\s+(?:\*|into|from)/i', $raw, 'SQL text was written');
    }

    public function test_statuses_and_gate_results_are_identical_with_the_recorder_on(): void
    {
        self::assertSame($this->expectedOrderScenario(), $this->runOrderScenario());
        self::assertNotSame([], $this->requests());
    }

    public function test_a_failing_recorder_disables_itself_and_the_test_still_passes(): void
    {
        $writer = new class('/nowhere', 1000, []) extends TraceWriter
        {
            public function append(array $record): bool
            {
                throw new \RuntimeException('disk exploded');
            }
        };
        $recorder = new TraceRecorder($this->app, new RecordingGuard, $writer, ['user_id']);
        $recorder->register();

        $this->actingAs($this->alice)->get('/orders/'.$this->aliceOrder->id)->assertOk();
        $this->actingAs($this->bob)->get('/orders/'.$this->aliceOrder->id)->assertForbidden();

        self::assertTrue($recorder->isDisabled());
    }

    public function test_without_middleware_marks_the_observation_as_altered(): void
    {
        $this->withoutMiddleware()->actingAs($this->alice)->get('/orders')->assertOk();

        self::assertTrue($this->requests('orders')[0]['middleware_altered']);
    }

    public function test_without_a_single_middleware_class_marks_the_observation_as_altered(): void
    {
        // The class the route's `auth` alias resolves to: Testbench before Laravel 11 maps it to its own subclass.
        // (The HTTP kernel copies the aliases into the router when it is built.)
        $this->app->make(Kernel::class);
        $auth = $this->app['router']->getMiddleware()['auth'] ?? Authenticate::class;
        $this->withoutMiddleware($auth)->actingAs($this->alice)->get('/orders/'.$this->aliceOrder->id)->assertOk();

        self::assertTrue($this->requests('orders/{order}')[0]['middleware_altered']);
    }

    public function test_fakes_are_recorded(): void
    {
        Mail::fake();
        $this->actingAs($this->alice)->get('/orders/'.$this->aliceOrder->id)->assertOk();

        self::assertContains('MailFake', $this->requests('orders/{order}')[0]['fakes']);
    }

    public function test_under_event_fake_the_request_still_closes_through_the_terminating_fallback(): void
    {
        Event::fake();
        $this->actingAs($this->alice)->get('/orders/'.$this->aliceOrder->id)->assertOk();

        $request = $this->requests('orders/{order}')[0];
        self::assertNull($request['status']);
        self::assertContains('EventFake', $request['fakes']);
    }

    public function test_side_effects_are_recorded_as_class_names_only(): void
    {
        Route::middleware(['web', 'auth'])->post('__t/effects', function () {
            event(new OrderPlaced);
            NotifyWarehouse::dispatch();
            Mail::to('someone@example.test')->send(new OrderReceipt);
            Notification::send(auth()->user(), new OrderShipped);

            return response()->json(['ok' => true]);
        });

        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->alice)->post('/__t/effects')->assertOk();

        $effects = $this->requests('__t/effects')[0]['side_effects'];
        self::assertSame([OrderPlaced::class], $effects['events']);
        self::assertContains(NotifyWarehouse::class, $effects['jobs']);
        self::assertSame([OrderReceipt::class], $effects['mail']);
        self::assertSame([OrderShipped::class.':'.NullChannel::class], $effects['notifications']);

        $raw = (string) file_get_contents(glob($this->dir.'/traces/trace-*.jsonl')[0]);
        self::assertStringNotContainsString('someone@example.test', $raw);
        self::assertStringNotContainsString('Thanks', $raw, 'mail content was written');
    }

    public function test_closure_routes_record_a_null_in_action_for_writes(): void
    {
        Route::middleware(['web', 'auth'])->get('__t/writer', function () {
            Order::create(['user_id' => auth()->id(), 'status' => 'x', 'total' => 1]);

            return response()->json([]);
        });

        $this->actingAs($this->alice)->get('/__t/writer')->assertOk();

        $queries = $this->requests('__t/writer')[0]['queries'];
        self::assertSame(1, $queries['insert']);
        self::assertSame([['table' => 'orders', 'verb' => 'insert', 'in_action' => null]], $queries['writes']);
    }

    public function test_controller_writes_are_in_action(): void
    {
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->alice)->delete('/orders/'.$this->aliceOrder->id)->assertOk();

        $queries = $this->requests('orders/{order}')[0]['queries'];
        self::assertSame(1, $queries['delete']);
        self::assertSame([['table' => 'orders', 'verb' => 'delete', 'in_action' => true]], $queries['writes']);
    }

    public function test_gateway_sub_requests_are_recorded_and_nest(): void
    {
        Route::middleware(['web', 'auth'])->get('__t/outer', function () {
            $result = app(ExecutionGateway::class)
                ->execute('order_get', ['order' => $this->aliceOrder->id], GuardAuthContext::for($this->alice));

            return response()->json(['inner' => $result->status]);
        });

        $this->actingAs($this->alice)->get('/__t/outer')->assertOk();

        $outer = $this->requests('__t/outer');
        $inner = $this->requests('orders/{order}');
        self::assertCount(1, $outer);
        self::assertCount(1, $inner);
        self::assertFalse($outer[0]['via_gateway']);
        self::assertTrue($inner[0]['via_gateway']);
        self::assertSame(200, $inner[0]['status']);
        self::assertSame(200, $outer[0]['status']);
        self::assertSame([], $outer[0]['gates'], 'the inner request keeps its own gate checks');
        self::assertCount(1, $inner[0]['gates']);
    }

    public function test_a_query_on_a_non_test_connection_writes_a_refusal_and_the_reader_rejects_the_file(): void
    {
        $this->actingAs($this->alice)->get('/orders')->assertOk();

        $production = new SQLiteConnection(new \PDO('sqlite::memory:'), 'secret_shop_db', '', ['name' => 'shop_live']);
        $this->app['events']->dispatch(new QueryExecuted('select 1', [], 0.1, $production));

        $refused = array_values(array_filter($this->records(), static fn (array $r): bool => $r['type'] === 'refused'));
        self::assertCount(1, $refused);
        self::assertStringContainsString("connection 'shop_live'", $refused[0]['reason']);
        self::assertStringNotContainsString('secret_shop_db', $refused[0]['reason'], 'only the connection name is reported');

        // Nothing is recorded after the refusal.
        $this->actingAs($this->alice)->get('/orders')->assertOk();
        self::assertCount(1, $this->requests('orders'));

        $set = (new TraceReader)->read($this->dir.'/traces');
        self::assertSame([], $set->files());
        self::assertStringContainsString('recorder refused', $set->rejectedFiles()[0]['reason']);
    }

    public function test_a_policy_the_host_did_not_use_is_neither_instantiated_nor_attributed(): void
    {
        $order = $this->aliceOrder;
        Gate::before(static fn () => true); // short-circuits before any policy is resolved
        Route::middleware(['web', 'auth'])->get('__t/admin-check', function () use ($order) {
            Gate::allows('view', $order);

            return response()->json([]);
        });

        $this->actingAs($this->alice)->get('/__t/admin-check')->assertOk();

        $gates = $this->requests('__t/admin-check')[0]['gates'];
        self::assertCount(1, $gates);
        self::assertSame('view', $gates[0]['ability']);
        self::assertNull($gates[0]['policy']);
        self::assertNull($gates[0]['policy_file_sha256']);
        self::assertFalse($this->app->resolved(OrderPolicy::class), 'the recorder must not build policies the host did not use');
    }

    public function test_the_form_request_and_closure_files_are_recorded_for_staleness(): void
    {
        Route::middleware(['web', 'auth'])->get('__t/closure', fn () => response()->json([]));

        $this->actingAs($this->alice)->get('/orders')->assertOk();
        $this->actingAs($this->alice)->get('/__t/closure')->assertOk();

        $form = $this->requests('orders')[0]['route']['form_requests'];
        self::assertSame([[
            'class' => 'Fixtures\\GatewayShop\\Http\\Requests\\IndexOrdersRequest',
            'sha256' => hash_file('sha256', $this->gatewayShopPath().'/app/Http/Requests/IndexOrdersRequest.php'),
        ]], $form);

        self::assertSame(hash_file('sha256', __FILE__), $this->requests('__t/closure')[0]['route']['action_file_sha256']);
        self::assertArrayNotHasKey('form_requests', $this->requests('__t/closure')[0]['route']);
    }
}
