<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Fixtures\GatewayShop\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Tests\Concerns\BootsGatewayShop;
use MohamedFayez\AiAssistant\Tests\TestCase;
use MohamedFayez\AiAssistant\Tools\ManifestPublisher;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * The qualification rules of ManifestPublisher, driven with hand-written
 * reports so each exclusion is proven independently of what discovery happens
 * to classify. Config is set to be as permissive as possible in every case.
 */
final class ManifestPublisherTest extends TestCase
{
    use BootsGatewayShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootGatewayShop();
    }

    protected function getEnvironmentSetUp($app): void
    {
        $this->gatewayShopEnvironment($app);
    }

    /**
     * A well-formed, qualifying read bound to the live `orders.index` route.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function op(array $overrides = []): array
    {
        return array_replace([
            'slug' => 'order.list',
            'description' => 'Order List',
            'kind' => 'read',
            'entry_points' => [[
                'type' => 'route',
                'http_methods' => ['GET'],
                'uri' => 'orders',
                'name' => 'orders.index',
                'controller_class' => OrderController::class,
                'controller_method' => 'index',
                'is_closure' => false,
                'middleware' => ['auth'],
            ]],
            'parameters' => [],
            'eligibility' => ['read_ok' => true, 'write_ok' => false, 'read_reasons' => [], 'write_reasons' => []],
            'has_conflict' => false,
        ], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $operations
     * @param  array<string, mixed>  $config
     */
    private function publish(array $operations, array $config = []): ToolManifest
    {
        $config += ['auto_enable_reads' => true, 'include' => ['*'], 'exclude' => [], 'descriptions' => []];
        $report = ['meta' => ['schema_version' => '1.0', 'generated_at' => 'now'], 'operations' => $operations];

        return (new ManifestPublisher($this->app['router'], $config, 'v-test'))->publish($report, 'r.json', 'sha', '2026-01-01T00:00:00Z');
    }

    /**
     * @return list<string>
     */
    private function published(ToolManifest $manifest): array
    {
        return array_map(static fn ($t) => $t->slug, $manifest->tools);
    }

    private function assertSkipped(ToolManifest $manifest, string $slug, string $reasonContains): void
    {
        self::assertNotContains($slug, $this->published($manifest));
        $reasons = array_column($manifest->skipped, 'reason', 'slug');
        self::assertArrayHasKey($slug, $reasons);
        self::assertStringContainsString($reasonContains, $reasons[$slug]);
    }

    public function test_a_qualifying_read_is_published(): void
    {
        $manifest = $this->publish([$this->op()]);

        self::assertSame(['order.list'], $this->published($manifest));
        self::assertSame('GET', $manifest->tools[0]->binding['method']);
        self::assertSame('v-test', $manifest->packageVersion);
    }

    public function test_write_destructive_and_unknown_kinds_are_never_published(): void
    {
        foreach (['write', 'destructive', 'unknown', 'READ', '', null] as $kind) {
            foreach ([true, false] as $auto) {
                $manifest = $this->publish([$this->op(['kind' => $kind])], ['auto_enable_reads' => $auto]);

                self::assertSame([], $manifest->tools, 'kind='.json_encode($kind));
                self::assertSame(1, count($manifest->skipped));
            }
        }

        $this->assertSkipped($this->publish([$this->op(['kind' => 'write'])]), 'order.list', 'kind=write');
        $this->assertSkipped($this->publish([$this->op(['kind' => 'destructive'])]), 'order.list', 'kind=destructive');
        $this->assertSkipped($this->publish([$this->op(['kind' => 'unknown'])]), 'order.list', 'kind=unknown');
    }

    public function test_reads_that_are_not_read_ok_are_never_published_even_when_included(): void
    {
        foreach ([false, null, 'yes', 1] as $readOk) {
            $op = $this->op(['eligibility' => ['read_ok' => $readOk]]);
            $manifest = $this->publish([$op], ['auto_enable_reads' => false, 'include' => ['order.list']]);
            self::assertSame([], $manifest->tools, json_encode($readOk));
        }

        $op = $this->op();
        unset($op['eligibility']);
        self::assertSame([], $this->publish([$op])->tools);

        $this->assertSkipped($this->publish([$this->op(['eligibility' => ['read_ok' => false]])]), 'order.list', 'not read_ok');
    }

    public function test_conflicted_operations_are_never_published(): void
    {
        foreach ([true, null, 1] as $conflict) {
            self::assertSame([], $this->publish([$this->op(['has_conflict' => $conflict])])->tools);
        }

        $op = $this->op();
        unset($op['has_conflict']);
        self::assertSame([], $this->publish([$op])->tools);

        $this->assertSkipped($this->publish([$this->op(['has_conflict' => true])]), 'order.list', 'conflicted');
    }

    public function test_closure_entry_points_are_never_published(): void
    {
        Route::middleware('auth')->get('closure-read', static fn () => ['x' => 1])->name('closure.read');
        $entry = ['type' => 'route', 'http_methods' => ['GET'], 'uri' => 'closure-read', 'name' => 'closure.read', 'controller_class' => null, 'controller_method' => null, 'is_closure' => true, 'middleware' => []];

        $manifest = $this->publish([$this->op(['entry_points' => [$entry]])]);
        $this->assertSkipped($manifest, 'order.list', 'closure');

        // A report that lies (claims a controller) for a route that is a Closure is caught live.
        $liar = ['controller_class' => OrderController::class, 'controller_method' => 'index', 'is_closure' => false] + $entry;
        self::assertSame([], $this->publish([$this->op(['entry_points' => [$liar]])])->tools);
    }

    public function test_non_get_entry_points_are_never_published(): void
    {
        $post = ['http_methods' => ['POST'], 'uri' => 'orders', 'name' => 'orders.store', 'controller_method' => 'store'] + $this->op()['entry_points'][0];
        $this->assertSkipped($this->publish([$this->op(['entry_points' => [$post]])]), 'order.list', 'no GET entry point');

        // The report says GET but the live route is POST-only (stale report).
        $stale = ['http_methods' => ['GET'], 'name' => 'orders.store', 'controller_method' => 'store'] + $post;
        $this->assertSkipped($this->publish([$this->op(['entry_points' => [$stale]])]), 'order.list', 'stale report');

        // A DELETE-only live route reported as GET by method+URI.
        $delete = ['http_methods' => ['GET'], 'uri' => 'orders/{order}', 'name' => null, 'controller_method' => 'destroy'] + $post;
        self::assertSame([], $this->publish([$this->op(['entry_points' => [$delete]])])->tools);
    }

    public function test_package_internal_routes_are_never_published(): void
    {
        $entry = ['controller_class' => 'MohamedFayez\\AiAssistant\\Http\\Controllers\\ChatController', 'controller_method' => 'index'] + $this->op()['entry_points'][0];

        $this->assertSkipped($this->publish([$this->op(['entry_points' => [$entry]])]), 'order.list', 'package-internal');
    }

    public function test_stale_entry_points_are_skipped(): void
    {
        $base = $this->op()['entry_points'][0];

        $renamed = ['controller_method' => 'gone'] + $base;
        $this->assertSkipped($this->publish([$this->op(['entry_points' => [$renamed]])]), 'order.list', 'stale report: re-run ai:discover');

        $missing = ['name' => 'no.such.route', 'uri' => 'no/such/uri'] + $base;
        $this->assertSkipped($this->publish([$this->op(['entry_points' => [$missing]])]), 'order.list', 'stale report: re-run ai:discover');

        $moved = ['uri' => 'orders-moved'] + $base;
        $this->assertSkipped($this->publish([$this->op(['entry_points' => [$moved]])]), 'order.list', 'stale report');
    }

    public function test_entry_point_preference_is_named_first_then_report_order(): void
    {
        $named = $this->op()['entry_points'][0];
        $plain = ['name' => null, 'uri' => 'whoami', 'controller_class' => OrderController::class, 'controller_method' => 'index'] + $named;
        // `$plain` is stale on purpose, so a wrong preference would skip the tool.
        $manifest = $this->publish([$this->op(['entry_points' => [$plain, $named]])]);

        self::assertSame(['order.list'], $this->published($manifest));
        self::assertSame('orders.index', $manifest->tools[0]->binding['route_name']);
    }

    public function test_a_stale_entry_does_not_stop_a_later_valid_one(): void
    {
        $stale = ['controller_method' => 'gone', 'name' => 'orders.index'] + $this->op()['entry_points'][0];
        $good = ['name' => null] + $this->op()['entry_points'][0];

        self::assertSame(['order.list'], $this->published($this->publish([$this->op(['entry_points' => [$stale, $good]])])));
    }

    public function test_exclude_always_wins_and_include_only_narrows(): void
    {
        $ops = [$this->op(), $this->op(['slug' => 'order.other'])];

        self::assertSame([], $this->publish($ops, ['exclude' => ['order.*']])->tools);
        self::assertSame(['order.other'], $this->published($this->publish($ops, ['exclude' => ['order.list']])));
        self::assertSame(['order.list'], $this->published($this->publish($ops, ['auto_enable_reads' => false, 'include' => ['order.list']])));
        self::assertSame([], $this->publish($ops, ['auto_enable_reads' => false, 'include' => []])->tools);
        // Wildcards are anchored: `order` does not match `order.list`.
        self::assertSame([], $this->publish($ops, ['auto_enable_reads' => false, 'include' => ['order']])->tools);
    }

    public function test_tool_names_are_unique_when_slugs_collide_after_sanitizing(): void
    {
        $ops = [$this->op(['slug' => 'order.list']), $this->op(['slug' => 'order_list'])];
        $names = array_map(static fn ($t) => $t->name, $this->publish($ops)->tools);

        self::assertSame(['order_list', 'order_list_2'], $names);
    }

    public function test_it_rejects_something_that_is_not_a_discovery_report(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ManifestPublisher($this->app['router'], [], 'v'))->publish(['nope' => 1], 'r', 's', 'now');
    }
}
