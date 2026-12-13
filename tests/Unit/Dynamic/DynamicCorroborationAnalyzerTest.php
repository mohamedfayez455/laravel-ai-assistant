<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Dynamic;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Analyzers\DynamicCorroborationAnalyzer;
use MohamedFayez\AiAssistant\Discovery\DynamicSummary;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\EntryPoint;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Tests\Concerns\BuildsTraces;
use PHPUnit\Framework\TestCase;

/**
 * Rules K1-K6, N1-N2, C1-C2, matching and staleness of the corroboration analyzer, on the
 * GatewayShop fixture (static route source) with hand-written observations.
 */
final class DynamicCorroborationAnalyzerTest extends TestCase
{
    use BuildsTraces;

    private const POLICY_FILE = 'app/Policies/OrderPolicy.php';

    // ------------------------------------------------------------------ matching

    public function test_an_observation_matches_by_action_uri_and_method(): void
    {
        $result = $this->discoverShop([
            $this->record(),
            $this->record(['route' => ['uri' => 'orders/{order}/nope'] + $this->record()['route']]),
            $this->record(['route' => ['methods' => ['PUT']] + $this->record()['route']]),
        ]);

        self::assertSame(1, $this->shopOp($result, 'order.get')->dynamic['observations']);
        self::assertSame(1, $result->meta['dynamic']['matched']);
        self::assertSame(2, $result->meta['dynamic']['unmatched']);
        self::assertSame(0, $result->meta['dynamic']['stale']);
        self::assertSame(3, $result->meta['dynamic']['observations']);
    }

    public function test_every_operation_gets_a_summary_when_traces_ran(): void
    {
        $result = $this->discoverShop([$this->record()]);

        self::assertSame(DynamicSummary::NOT_OBSERVED, $this->shopOp($result, 'order.list')->dynamic['status']);
        self::assertNull($this->shopOp($this->discoverShop(null), 'order.list')->dynamic);
        self::assertArrayNotHasKey('dynamic', $this->discoverShop(null)->meta);
    }

    // ----------------------------------------------------------------- staleness

    public function test_a_changed_controller_file_makes_the_observation_stale(): void
    {
        $result = $this->discoverShop([$this->record(['route' => ['action_file_sha256' => str_repeat('0', 64)] + $this->record()['route']])]);

        $op = $this->shopOp($result, 'order.get');
        self::assertSame(0, $op->dynamic['observations']);
        self::assertSame(1, $op->dynamic['stale_observations']);
        self::assertSame([], $this->dynamicEvidence($op));
        self::assertSame(1, $result->meta['dynamic']['stale']);
        self::assertSame(0, $result->meta['dynamic']['matched']);
    }

    public function test_a_changed_policy_file_makes_the_observation_stale(): void
    {
        $stale = ['policy_file_sha256' => str_repeat('0', 64)] + $this->gate(true);

        $result = $this->discoverShop([$this->record(['gates' => [$stale]])]);

        self::assertSame(1, $this->shopOp($result, 'order.get')->dynamic['stale_observations']);
        self::assertSame([], $this->dynamicEvidence($this->shopOp($result, 'order.get')));
    }

    public function test_a_policy_outside_the_index_cannot_be_verified_and_is_stale(): void
    {
        $unknown = ['policy' => 'Elsewhere\\Policies\\GhostPolicy'] + $this->gate(true);

        self::assertSame(1, $this->shopOp($this->discoverShop([$this->record(['gates' => [$unknown]])]), 'order.get')->dynamic['stale_observations']);
    }

    public function test_the_middleware_list_is_not_compared_with_the_static_route_source(): void
    {
        $record = $this->record(['route' => ['middleware' => ['web', 'something-else']] + $this->record()['route']]);

        $result = $this->discoverShop([$record]);

        self::assertSame(1, $this->shopOp($result, 'order.get')->dynamic['observations']);
        self::assertFalse($result->meta['dynamic']['route_source_middleware_checked']);
    }

    // ---------------------------------------------------------------- K1 to K6

    public function test_k1_exercised_is_strong_test_evidence_with_the_status_mix_and_a_citation(): void
    {
        $other = $this->record(['status' => 403, 'test' => ['method' => 'test_stranger', 'line' => 52] + $this->record()['test']]);
        $op = $this->shopOp($this->discoverShop([$this->record(), $this->record(), $other]), 'order.get');

        $k1 = null;
        foreach ($op->evidence as $e) {
            if ($e->isDynamic() && $e->category === 'test') {
                $k1 = $e;
            }
        }

        self::assertNotNull($k1);
        self::assertSame(EvidenceStrength::StrongInference, $k1->strength);
        self::assertSame('Observed at runtime: 3 request(s) from 2 test(s) reached this route (200×2, 403×1).', $k1->statement);
        self::assertSame('tests/Feature/OrderTest.php', $k1->citations[0]->file);
        self::assertSame(41, $k1->citations[0]->lineStart);
        self::assertSame('Tests\\Feature\\OrderTest', $k1->citations[0]->class);
        self::assertContains('K1', $op->dynamic['corroborated_by']);
    }

    public function test_k2_k3_a_denied_non_owner_and_the_observed_check(): void
    {
        $denied = $this->record(['status' => 403, 'bound' => [['owned_by_actor' => false] + $this->record()['bound'][0]], 'gates' => [$this->gate(false)]]);

        $result = $this->discoverShop([$this->record(), $denied]);
        $op = $this->shopOp($result, 'order.get');
        $lines = $this->dynamicEvidence($op);

        $this->assertHasLine($lines, 'ownership strong_inference Runtime: a non-owner request was denied (403) [by OrderPolicy::view].');
        $this->assertHasLine($lines, "authorization strong_inference Runtime: ability 'view' evaluated on Order (allowed 1, denied 1).");
        self::assertSame(DynamicSummary::CORROBORATED, $op->dynamic['status']);
        self::assertSame(['K1', 'K2', 'K3', 'K4'], $op->dynamic['corroborated_by']);
        self::assertSame([['ability' => 'view', 'policy' => 'Fixtures\\GatewayShop\\Policies\\OrderPolicy', 'allowed' => 1, 'denied' => 1]], $op->dynamic['gates']);
        self::assertSame(['200' => 1, '403' => 1], $op->dynamic['statuses']);
    }

    public function test_k4_a_read_confirmed_only_without_writes_and_only_for_reads(): void
    {
        $this->assertHasLine(
            $this->dynamicEvidence($this->shopOp($this->discoverShop([$this->record(), $this->record(['status' => 204])]), 'order.get')),
            'read_write strong_inference Runtime: no database writes in 2 successful request(s).',
        );

        $writing = $this->record(['queries' => $this->queries([['table' => 'users', 'verb' => 'update', 'in_action' => false]])]);
        self::assertNotContains('K4', $this->shopOp($this->discoverShop([$this->record(), $writing]), 'order.get')->dynamic['corroborated_by']);

        $store = $this->recordFor('POST', 'orders', 'OrderController', 'store', ['status' => 201]);
        self::assertNotContains('K4', $this->shopOp($this->discoverShop([$store]), 'order.create')->dynamic['corroborated_by']);
    }

    public function test_k4_ignores_bookkeeping_writes_but_not_a_write_the_list_cannot_explain(): void
    {
        $session = $this->record(['queries' => $this->queries([['table' => 'sessions', 'verb' => 'update', 'in_action' => false]])]);
        self::assertContains('K4', $this->shopOp($this->discoverShop([$session]), 'order.get')->dynamic['corroborated_by']);

        $unexplained = $this->record(['queries' => ['update' => 3] + $this->queries([['table' => 'sessions', 'verb' => 'update', 'in_action' => false]])]);
        self::assertNotContains('K4', $this->shopOp($this->discoverShop([$unexplained]), 'order.get')->dynamic['corroborated_by']);
    }

    public function test_k5_side_effects_are_listed_by_kind(): void
    {
        $store = $this->recordFor('POST', 'orders', 'OrderController', 'store', ['status' => 201, 'side_effects' => [
            'events' => ['Fixtures\\GatewayShop\\Effects\\OrderPlaced'], 'jobs' => ['Fixtures\\GatewayShop\\Effects\\NotifyWarehouse'],
            'mail' => ['Fixtures\\GatewayShop\\Effects\\OrderReceipt'], 'notifications' => ['Fixtures\\GatewayShop\\Effects\\OrderShipped:mail'],
        ]]);

        $lines = $this->dynamicEvidence($this->shopOp($this->discoverShop([$store]), 'order.create'));

        $this->assertHasLine($lines, 'side_effect strong_inference Observed at runtime: events [OrderPlaced], jobs [NotifyWarehouse], mail [OrderReceipt], notifications [OrderShipped:mail].');
    }

    public function test_k6_a_select_bound_to_the_caller_is_only_a_weak_note(): void
    {
        $record = $this->recordFor('GET', 'orders', 'OrderController', 'index', ['queries' => $this->queries([], ['orders'])]);

        $this->assertHasLine($this->dynamicEvidence($this->shopOp($this->discoverShop([$record]), 'order.list')), "ownership weak_inference Runtime: a SELECT on orders was bound to the caller's id.");
    }

    // ------------------------------------------------------------------- N1, N2

    public function test_n1_a_write_outside_the_action_is_a_note_not_a_conflict(): void
    {
        $touch = $this->recordFor('GET', 'orders/count', 'OrderController', 'count', ['queries' => $this->queries([
            ['table' => 'users', 'verb' => 'update', 'in_action' => false],
            ['table' => 'sessions', 'verb' => 'update', 'in_action' => false],
        ])]);

        $op = $this->shopOp($this->discoverShop([$touch]), 'order.count');
        $lines = $this->dynamicEvidence($op);

        $this->assertHasLine($lines, 'read_write weak_inference Runtime: a write to users (update) happened outside the action');
        self::assertCount(1, array_filter($lines, static fn (string $l): bool => str_contains($l, 'outside the action')), 'sessions is bookkeeping');
        self::assertFalse($op->hasConflict());
        self::assertSame([], $op->dynamic['contradicted_by']);
    }

    public function test_n1_marks_closure_routes_where_the_action_cannot_be_known(): void
    {
        $touch = $this->recordFor('GET', 'orders/count', 'OrderController', 'count', ['queries' => $this->queries([['table' => 'users', 'verb' => 'update', 'in_action' => null]])]);

        $this->assertHasLine($this->dynamicEvidence($this->shopOp($this->discoverShop([$touch]), 'order.count')), 'users (update) [closure route]');
    }

    public function test_n2_a_non_owner_allowed_by_a_check_is_noted_and_is_not_a_contradiction(): void
    {
        $admin = $this->record(['bound' => [['owned_by_actor' => false] + $this->record()['bound'][0]], 'gates' => [$this->gate(true)]]);

        $op = $this->shopOp($this->discoverShop([$admin]), 'order.get');

        $this->assertHasLine($this->dynamicEvidence($op), 'ownership weak_inference Runtime: a non-owner was allowed by OrderPolicy::view (e.g. an admin rule) — host authorization decided.');
        self::assertFalse($op->hasConflict());
        self::assertSame([], $op->dynamic['flags']);
    }

    // ------------------------------------------------------------------------ C1

    private function trackRecord(array $override = []): array
    {
        return $override + $this->recordFor('GET', 'orders/{order}/track', 'OrderController', 'track', [
            'bound' => $this->record()['bound'], 'gates' => [$this->gate(true)],
            'queries' => $this->queries([['table' => 'orders', 'verb' => 'update', 'in_action' => true]]),
        ]);
    }

    public function test_c1_a_write_inside_a_read_action_is_a_conflict(): void
    {
        $op = $this->shopOp($this->discoverShop([$this->trackRecord()]), 'order.track');

        self::assertTrue($op->hasConflict());
        self::assertFalse($op->eligibility->readOk);
        self::assertContains('Has an unresolved conflict.', $op->eligibility->readReasons);
        self::assertSame(['C1'], $op->dynamic['contradicted_by']);
        self::assertSame(DynamicSummary::CONTRADICTED, $op->dynamic['status']);
        $conflict = $op->conflicts()[0];
        self::assertTrue($conflict->isDynamic());
        self::assertSame('read_write', $conflict->category);
        self::assertStringContainsString('wrote to orders (update) inside the action', $conflict->statement);
        self::assertSame('tests/Feature/OrderTest.php', $conflict->citations[0]->file);

        self::assertTrue($this->shopOp($this->discoverShop(null), 'order.track')->eligibility->readOk, 'static analysis alone cannot see the service');
    }

    public function test_c1_needs_an_in_action_write_a_success_a_clean_run_and_a_non_ignored_table(): void
    {
        $writes = static fn (bool $inAction, string $table = 'orders'): array => [['table' => $table, 'verb' => 'update', 'in_action' => $inAction]];
        $cases = [
            'outside the action' => $this->trackRecord(['queries' => $this->queries($writes(false))]),
            'bookkeeping table' => $this->trackRecord(['queries' => $this->queries($writes(true, 'sessions'))]),
            'denied' => $this->trackRecord(['status' => 403]),
            'middleware altered' => $this->trackRecord(['middleware_altered' => true]),
            'events faked' => $this->trackRecord(['fakes' => ['EventFake']]),
        ];

        foreach ($cases as $why => $record) {
            self::assertFalse($this->shopOp($this->discoverShop([$record]), 'order.track')->hasConflict(), $why);
        }

        self::assertTrue($this->shopOp($this->discoverShop([$this->trackRecord(['queries' => $this->queries($writes(true, 'sessions'))])], false, []), 'order.track')->hasConflict(), 'ignore list is configurable');
    }

    public function test_c1_only_applies_to_reads(): void
    {
        $store = $this->recordFor('POST', 'orders', 'OrderController', 'store', ['status' => 201, 'queries' => $this->queries([['table' => 'orders', 'verb' => 'insert', 'in_action' => true]])]);

        self::assertFalse($this->shopOp($this->discoverShop([$store]), 'order.create')->hasConflict());
    }

    // ------------------------------------------------------------------------ C2

    private function summaryRecord(): array
    {
        return $this->recordFor('GET', 'orders/{order}/summary', 'OrderController', 'summary', [
            'bound' => [['owned_by_actor' => false] + $this->record()['bound'][0]], 'gates' => [],
        ]);
    }

    public function test_c2_a_lying_owner_check_contradicts_the_static_claim(): void
    {
        self::assertTrue($this->shopOp($this->discoverShop(null, true), 'order.summary')->eligibility->readOk, 'baseline: the helper is credited');

        $op = $this->shopOp($this->discoverShop([$this->summaryRecord()], true), 'order.summary');

        self::assertTrue($op->hasConflict());
        self::assertFalse($op->eligibility->readOk);
        self::assertSame(['C2'], $op->dynamic['contradicted_by']);
        self::assertSame([], $op->dynamic['flags']);
        self::assertStringContainsString("a non-owner received a successful response for Order 'order' without any authorization check", $op->conflicts()[0]->statement);
    }

    public function test_c2_without_a_static_claim_only_flags_the_operation(): void
    {
        $op = $this->shopOp($this->discoverShop([$this->summaryRecord()], false), 'order.summary');

        self::assertFalse($op->hasConflict());
        self::assertSame([DynamicSummary::FLAG_CROSS_OWNER_UNCHECKED], $op->dynamic['flags']);
        self::assertSame('tests/Feature/OrderTest.php:41', $op->dynamic['flag_sources']['cross_owner_unchecked']);
        $this->assertHasLine($this->dynamicEvidence($op), 'ownership weak_inference Runtime: a non-owner received a successful response');
        self::assertSame(['K1', 'K4'], $op->dynamic['corroborated_by']);
    }

    public function test_c2_needs_a_success_an_authenticated_actor_a_non_owner_and_no_check_on_the_param(): void
    {
        $cases = [
            'denied' => ['status' => 404] + $this->summaryRecord(),
            'guest' => ['actor' => ['authenticated' => false, 'guard' => null]] + $this->summaryRecord(),
            'owner' => ['bound' => $this->record()['bound']] + $this->summaryRecord(),
            'checked' => ['gates' => [$this->gate(true)]] + $this->summaryRecord(),
            'unknown ownership' => ['bound' => [['owned_by_actor' => null] + $this->record()['bound'][0]]] + $this->summaryRecord(),
        ];

        foreach ($cases as $why => $record) {
            $op = $this->shopOp($this->discoverShop([$record], true), 'order.summary');
            self::assertFalse($op->hasConflict(), $why);
            self::assertSame([], $op->dynamic['flags'], $why);
        }
    }

    public function test_c2_a_denied_check_followed_by_a_success_is_not_a_check(): void
    {
        $record = ['gates' => [$this->gate(false)]] + $this->summaryRecord();

        $op = $this->shopOp($this->discoverShop([$record], true), 'order.summary');

        self::assertTrue($op->hasConflict());
        self::assertSame(['C2'], $op->dynamic['contradicted_by']);
    }

    public function test_k4_other_statements_are_not_a_clean_read(): void
    {
        $other = $this->record(['queries' => ['other' => 1] + $this->queries()]);

        self::assertNotContains('K4', $this->shopOp($this->discoverShop([$other]), 'order.get')->dynamic['corroborated_by']);
        self::assertContains('K4', $this->shopOp($this->discoverShop([$this->record()]), 'order.get')->dynamic['corroborated_by']);
    }

    public function test_a_changed_form_request_file_makes_the_observation_stale(): void
    {
        $request = 'Fixtures\\GatewayShop\\Http\\Requests\\IndexOrdersRequest';
        $index = fn (string $hash): array => $this->recordFor('GET', 'orders', 'OrderController', 'index', [
            'route' => ['form_requests' => [['class' => $request, 'sha256' => $hash]]] + $this->recordFor('GET', 'orders', 'OrderController', 'index')['route'],
        ]);

        $current = $this->shopOp($this->discoverShop([$index($this->shopHash('app/Http/Requests/IndexOrdersRequest.php'))]), 'order.list');
        self::assertSame(1, $current->dynamic['observations']);

        $stale = $this->shopOp($this->discoverShop([$index(str_repeat('0', 64))]), 'order.list');
        self::assertSame(0, $stale->dynamic['observations']);
        self::assertSame(1, $stale->dynamic['stale_observations']);
    }

    public function test_a_closure_route_observation_is_stale_unless_its_route_file_is_unchanged(): void
    {
        $base = $this->shopPath();
        $context = new AnalysisContext(CodebaseIndex::build($base, [$base.'/app']), $base);
        $entry = new EntryPoint('route', ['GET'], 'ping', null, null, null, true, ['web', 'auth']);

        $observed = function (?string $hash) use ($entry, $context): int {
            $record = $this->record(['route' => [
                'methods' => ['GET'], 'uri' => 'ping', 'name' => null, 'action' => 'Closure',
                'middleware' => ['web', 'auth'], 'action_file_sha256' => $hash,
            ]]);
            $draft = new OperationDraft('ping');
            $draft->entryPoints = [$entry];
            (new DynamicCorroborationAnalyzer($this->traceSet([$record])))->analyze($draft, $context);

            return $draft->dynamic->observations;
        };

        self::assertSame(1, $observed($this->shopHash('routes/web.php')), 'the route file is unchanged');
        self::assertSame(0, $observed(str_repeat('0', 64)), 'the route file changed');
        self::assertSame(1, $observed(null), 'older traces carry no hash and cannot be checked');
    }

    // ------------------------------------------------------------- unclean runs

    public function test_an_altered_middleware_run_counts_for_k1_only(): void
    {
        $altered = $this->record(['middleware_altered' => true]);
        $op = $this->shopOp($this->discoverShop([$altered]), 'order.get');

        self::assertSame(['K1'], $op->dynamic['corroborated_by']);
        self::assertSame(1, $op->dynamic['observations']);
        self::assertSame(0, $op->dynamic['clean_observations']);
        self::assertCount(1, $this->dynamicEvidence($op));

        $writing = $this->trackRecord(['middleware_altered' => true]);
        self::assertFalse($this->shopOp($this->discoverShop([$writing]), 'order.track')->hasConflict());
    }

    public function test_a_faked_event_bus_does_not_confirm_a_read(): void
    {
        $op = $this->shopOp($this->discoverShop([$this->record(['fakes' => ['EventFake']])]), 'order.get');

        self::assertNotContains('K4', $op->dynamic['corroborated_by']);
        self::assertContains('K3', $op->dynamic['corroborated_by']);
        self::assertSame(['EventFake'], $op->dynamic['fakes']);
    }

    // ------------------------------------------------------------------ summary

    public function test_the_summary_is_sorted_deterministic_and_independent_of_record_order(): void
    {
        $a = $this->record(['test' => ['method' => 'test_b'] + $this->record()['test']]);
        $b = $this->record(['status' => 403, 'test' => ['method' => 'test_a'] + $this->record()['test'], 'gates' => [$this->gate(false)]]);

        $one = $this->shopOp($this->discoverShop([$a, $b]), 'order.get');
        $two = $this->shopOp($this->discoverShop([$b, $a]), 'order.get');

        self::assertSame($one->toArray(), $two->toArray());
        self::assertSame(['Tests\\Feature\\OrderTest::test_a', 'Tests\\Feature\\OrderTest::test_b'], $one->dynamic['tests']);
    }

    public function test_summaries_merge_for_merged_operations(): void
    {
        $x = new DynamicSummary(2, 1, 2, ['A::a'], [200 => 2], ['authenticated' => 2, 'guest' => 0],
            ['view|P' => ['ability' => 'view', 'policy' => 'P', 'allowed' => 2, 'denied' => 0]],
            ['select' => 2, 'insert' => 0, 'update' => 0, 'delete' => 0, 'other' => 0, 'tables' => ['orders']],
            ['events' => ['E'], 'jobs' => [], 'mail' => [], 'notifications' => []], [], [], ['K1'], []);
        $y = new DynamicSummary(1, 0, 0, ['B::b'], [200 => 1, 403 => 1], ['authenticated' => 1, 'guest' => 1],
            ['view|P' => ['ability' => 'view', 'policy' => 'P', 'allowed' => 0, 'denied' => 1]],
            ['select' => 1, 'insert' => 1, 'update' => 0, 'delete' => 0, 'other' => 0, 'tables' => ['users']],
            ['events' => [], 'jobs' => ['J'], 'mail' => [], 'notifications' => []], ['EventFake'], [DynamicSummary::FLAG_CROSS_OWNER_UNCHECKED], ['K2'], ['C1'], [DynamicSummary::FLAG_CROSS_OWNER_UNCHECKED => 'tests/A.php:3']);

        $m = $x->merge($y)->toArray();

        self::assertSame(3, $m['observations']);
        self::assertSame(1, $m['stale_observations']);
        self::assertSame(['A::a', 'B::b'], $m['tests']);
        self::assertSame([200 => 3, 403 => 1], $m['statuses']);
        self::assertSame(['authenticated' => 3, 'guest' => 1], $m['actors']);
        self::assertSame([['ability' => 'view', 'policy' => 'P', 'allowed' => 2, 'denied' => 1]], $m['gates']);
        self::assertSame(3, $m['queries']['select']);
        self::assertSame(['orders', 'users'], $m['queries']['tables']);
        self::assertSame(['E'], $m['side_effects']['events']);
        self::assertSame(['J'], $m['side_effects']['jobs']);
        self::assertSame(['K1', 'K2'], $m['corroborated_by']);
        self::assertSame(['C1'], $m['contradicted_by']);
        self::assertSame('contradicted', $m['status']);
        self::assertSame([DynamicSummary::FLAG_CROSS_OWNER_UNCHECKED], $m['flags']);
        self::assertSame('tests/A.php:3', $m['flag_sources']['cross_owner_unchecked']);
    }

    public function test_stats_count_observed_corroborated_and_contradicted_operations(): void
    {
        $result = $this->discoverShop([$this->record(), $this->trackRecord()]);

        $stats = $result->stats();
        self::assertSame(2, $stats['dynamic_observed']);
        self::assertSame(1, $stats['dynamic_corroborated']);
        self::assertSame(1, $stats['dynamic_contradicted']);
        self::assertArrayNotHasKey('dynamic_observed', $this->discoverShop(null)->stats());
    }
}
