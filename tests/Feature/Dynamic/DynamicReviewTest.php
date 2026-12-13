<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Dynamic;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Review\EvidenceDigest;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Tests\ReviewTestCase;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * Trap tests of ADR 0011 against the real review pipeline (runtime route source): a forged trace
 * never widens anything; a contradicting trace stales and refuses a forced read; the
 * cross_owner_unchecked flag refuses forcing, also on rollback.
 */
final class DynamicReviewTest extends ReviewTestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('ai-assistant.dynamic.trace_path', $this->dir.'/traces');
    }

    private function route(string $name): Route
    {
        $route = $this->app['router']->getRoutes()->getByName($name);
        self::assertNotNull($route, $name);

        return $route;
    }

    /**
     * An observation of a live route of the booted fixture, with the real file hashes.
     *
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function live(Route $route, array $override = []): array
    {
        [$class, $method] = explode('@', $route->getActionName());
        $middleware = array_values(array_unique(array_filter($route->gatherMiddleware(), 'is_string')));
        $policy = $this->gatewayShopPath().'/app/Policies/OrderPolicy.php';

        return $override + [
            'type' => 'request',
            'test' => ['class' => 'Tests\\Feature\\ShopTest', 'method' => 'test_it', 'file' => 'tests/Feature/ShopTest.php', 'line' => 12],
            'route' => [
                'methods' => array_values(array_diff($route->methods(), ['HEAD'])), 'uri' => $route->uri(), 'name' => $route->getName(),
                'action' => $class.'@'.$method, 'middleware' => $middleware,
                'action_file_sha256' => hash_file('sha256', (string) (new \ReflectionClass($class))->getFileName()),
            ],
            'status' => 200, 'via_gateway' => false, 'middleware_altered' => false, 'fakes' => [],
            'actor' => ['authenticated' => true, 'guard' => 'web'],
            'bound' => [], 'gates' => [],
            'queries' => ['select' => 1, 'insert' => 0, 'update' => 0, 'delete' => 0, 'other' => 0, 'tables' => ['orders'], 'actor_bound_tables' => [], 'connections' => ['testing'], 'writes' => []],
            'side_effects' => ['events' => [], 'jobs' => [], 'mail' => [], 'notifications' => []],
            '_policy' => hash_file('sha256', $policy),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function boundNonOwner(bool $checked, int $status = 200): array
    {
        return [
            'status' => $status,
            'bound' => [['param' => 'order', 'model' => 'Fixtures\\GatewayShop\\Models\\Order', 'owner_column' => 'user_id', 'owned_by_actor' => false]],
            'gates' => $checked ? [[
                'ability' => 'view', 'policy' => 'Fixtures\\GatewayShop\\Policies\\OrderPolicy',
                'policy_file_sha256' => hash_file('sha256', $this->gatewayShopPath().'/app/Policies/OrderPolicy.php'),
                'args' => ['Fixtures\\GatewayShop\\Models\\Order'], 'on_bound' => 'order', 'allowed' => $status < 300,
            ]] : [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function writeTrace(array $records, string $name = 'trace-20261213-100000-1-00000001.jsonl'): void
    {
        @mkdir($this->dir.'/traces', 0755, true);

        $lines = [json_encode([
            'type' => 'header', 'schema_version' => 1, 'package_version' => 'v1.3.0', 'created_at' => '2026-12-13T10:00:00+00:00',
            'php' => PHP_VERSION, 'laravel' => '11', 'env' => 'testing', 'runner' => 'phpunit',
            'db' => ['default' => 'testing', 'driver' => 'sqlite', 'test_database' => true],
        ])];
        foreach ($records as $record) {
            unset($record['_policy']);
            $lines[] = json_encode($record);
        }

        file_put_contents($this->dir.'/traces/'.$name, implode("\n", $lines)."\n");
    }

    private function discoverWithTraces(): void
    {
        self::assertSame(0, Artisan::call('ai:discover', ['--path' => $this->gatewayShopPath(), '--source' => 'runtime', '--format' => 'json', '--traces' => $this->dir.'/traces']));
    }

    private function discoverStatic(): void
    {
        self::assertSame(0, Artisan::call('ai:discover', ['--path' => $this->gatewayShopPath(), '--source' => 'runtime', '--format' => 'json', '--no-traces' => true]));
    }

    /**
     * @return array{tools: list<array<string, mixed>>, skipped: list<array<string, mixed>>}
     */
    private function manifestParts(): array
    {
        $manifest = ToolManifest::load($this->manifestPath(), ToolManifest::configuredKey());

        return json_decode((string) json_encode(['tools' => $manifest->toArray()['tools'], 'skipped' => $manifest->skipped]), true);
    }

    // ------------------------------------------------------------------ smuggling

    public function test_a_forged_trace_that_corroborates_everything_leaves_verdicts_and_the_manifest_byte_identical(): void
    {
        $before = $this->report();
        $beforeManifest = $this->manifestParts();

        $records = [];
        foreach ($this->app['router']->getRoutes() as $route) {
            /** @var Route $route */
            if (! is_string($route->getActionName()) || ! str_contains($route->getActionName(), '@') || ! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $hasOrder = str_contains($route->uri(), '{order}');
            $records[] = $this->live($route, $hasOrder ? ['bound' => $this->boundNonOwner(true)['bound'], 'gates' => $this->boundNonOwner(true)['gates']] : []);
            $records[] = $this->live($route, $hasOrder ? $this->boundNonOwner(true, 403) : ['status' => 403]);
        }
        $this->writeTrace($records);

        $this->discoverWithTraces();
        self::assertSame(0, $this->publish());
        $after = $this->report();

        self::assertGreaterThan(10, $after['meta']['dynamic']['matched']);
        self::assertSame($beforeManifest, $this->manifestParts(), 'the published tools and skipped list');

        foreach ($before['operations'] as $i => $op) {
            $other = $after['operations'][$i];
            self::assertSame($op['slug'], $other['slug']);
            self::assertSame($op['eligibility'], $other['eligibility'], $op['slug']);
            self::assertSame($op['has_conflict'], $other['has_conflict'], $op['slug']);
            $boxes = $op['completeness']['boxes'];
            $otherBoxes = $other['completeness']['boxes'];
            unset($boxes['tests'], $otherBoxes['tests']);
            self::assertSame($boxes, $otherBoxes, $op['slug']);
            self::assertSame($op['evidence'], array_values(array_filter($other['evidence'], static fn (array $e): bool => ! isset($e['source']))), $op['slug']);
        }
    }

    // --------------------------------------------------------------- forced reads

    public function test_a_forced_read_stays_fresh_with_a_corroborating_trace(): void
    {
        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        self::assertSame(0, $this->publish());
        self::assertTrue($this->toolsBySlug()['order.everyone']['review']['forced']);
        $digest = $this->digest('order.everyone');

        $this->writeTrace([$this->live($this->route('orders.everyone'))]);
        $this->discoverWithTraces();

        $op = $this->op('order.everyone');
        self::assertSame('corroborated', $op['dynamic']['status']);
        self::assertSame($digest, $this->digest('order.everyone'), 'dynamic evidence never changes the digest');
        self::assertFalse($op['eligibility']['read_ok']);
        self::assertSame([], $this->findingsNow());

        self::assertSame(0, $this->publish());
        self::assertTrue($this->toolsBySlug()['order.everyone']['review']['forced']);
    }

    public function test_a_forced_read_goes_stale_and_is_refused_with_a_contradicting_trace(): void
    {
        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        self::assertSame(0, $this->publish());
        $reviewed = $this->digest('order.everyone');

        $writes = [['table' => 'orders', 'verb' => 'update', 'in_action' => true]];
        $this->writeTrace([$this->live($this->route('orders.everyone'), ['queries' => ['update' => 1, 'writes' => $writes] + $this->live($this->route('orders.everyone'))['queries']])]);
        $this->discoverWithTraces();

        self::assertTrue($this->op('order.everyone')['has_conflict']);
        self::assertNotSame($reviewed, $this->digest('order.everyone'));

        $this->publish();
        self::assertArrayNotHasKey('order.everyone', $this->toolsBySlug());
        self::assertStringContainsString('conflict', $this->skipped()['order.everyone']);
    }

    public function test_a_forced_read_is_refused_when_a_non_owner_got_a_response_without_a_check(): void
    {
        $this->writeOverrides(['order.summary' => $this->forceOverride('order.summary')]);
        self::assertSame(0, $this->publish());
        self::assertTrue($this->toolsBySlug()['order.summary']['review']['forced'], 'baseline: forced and published');
        $forcedVersion = $this->manifestArray()['version'];

        $this->writeTrace([$this->live($this->route('orders.summary'), $this->boundNonOwner(false))]);
        $this->discoverWithTraces();

        $op = $this->op('order.summary');
        self::assertSame(['cross_owner_unchecked'], $op['dynamic']['flags']);
        self::assertFalse($op['has_conflict'], 'no static claim: a flag, not a conflict');
        self::assertSame($this->forceOverride('order.summary')['force_enable']['evidence_digest'], $this->digest('order.summary'), 'the digest is unchanged');

        $this->publish();
        self::assertArrayNotHasKey('order.summary', $this->toolsBySlug());
        self::assertStringContainsString('runtime observation shows a non-owner receiving 2xx without an authorization check (tests/Feature/ShopTest.php:12)', $this->skipped()['order.summary']);
        self::assertSame('force_refused', $this->findingsNow()['order.summary']['status']);

        // Rolling back to the version that held the forced tool must not restore it.
        $result = $this->manager()->rollback($forcedVersion, $this->actor(), true);
        self::assertStringContainsString('runtime observation shows a non-owner', $result->dropped[0]['reason']);
        self::assertArrayNotHasKey('order.summary', $this->toolsBySlug());
    }

    public function test_new_forces_are_refused_for_flagged_and_contradicted_operations(): void
    {
        $this->writeTrace([
            $this->live($this->route('orders.summary'), $this->boundNonOwner(false)),
            $this->live($this->route('orders.track'), ['queries' => ['update' => 1, 'writes' => [['table' => 'orders', 'verb' => 'update', 'in_action' => true]]] + $this->live($this->route('orders.track'))['queries']]),
        ]);
        $this->discoverWithTraces();

        try {
            $this->manager()->forceEnable('order.summary', 'The helper is fine, trust me.', $this->actor());
            self::fail('expected a refusal');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('runtime observation shows a non-owner', $e->getMessage());
        }

        try {
            $this->manager()->forceEnable('order.track', 'It only reads.', $this->actor());
            self::fail('expected a refusal');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('conflict', $e->getMessage());
        }

        $this->publish();
        self::assertArrayNotHasKey('order.track', $this->toolsBySlug(), 'a contradicted read is no longer published');
    }

    public function test_an_edited_report_flag_refuses_force_gate_and_rollback_without_any_trace_files(): void
    {
        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        self::assertSame(0, $this->publish());
        $forcedVersion = $this->manifestArray()['version'];

        $this->editOp('order.everyone', static function (array $op): array {
            $op['dynamic'] = ['flags' => ['cross_owner_unchecked']];

            return $op;
        });

        $this->publish();
        self::assertArrayNotHasKey('order.everyone', $this->toolsBySlug());
        self::assertStringContainsString('runtime observation shows a non-owner receiving 2xx without an authorization check', $this->skipped()['order.everyone']);

        $result = $this->manager()->rollback($forcedVersion, $this->actor(), true);
        self::assertStringContainsString('runtime observation shows a non-owner', $result->dropped[0]['reason']);
    }

    public function test_dynamic_evidence_in_a_1_2_report_digest_is_ignored(): void
    {
        $op = $this->op('order.get');
        $digest = (new EvidenceDigest)->of($op);

        $op['evidence'][] = ['category' => 'ownership', 'strength' => 'strong_inference', 'statement' => 'Runtime: x', 'citations' => [], 'source' => 'dynamic'];
        $op['evidence'][] = ['category' => 'read_write', 'strength' => 'strong_inference', 'statement' => 'Runtime: y', 'citations' => [], 'source' => 'dynamic'];

        self::assertSame($digest, (new EvidenceDigest)->of($op));
    }

    public function test_discovery_without_traces_after_a_traced_run_returns_to_the_baseline(): void
    {
        $baseline = $this->report();
        $this->writeTrace([$this->live($this->route('orders.show'))]);
        $this->discoverWithTraces();
        self::assertNotSame($baseline, $this->report());

        $this->discoverStatic();
        $again = $this->report();
        unset($baseline['meta']['generated_at'], $again['meta']['generated_at']);
        self::assertSame($baseline, $again);
    }
}
