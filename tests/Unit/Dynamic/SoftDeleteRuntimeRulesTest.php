<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Dynamic;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\StaticRouteProvider;
use MohamedFayez\AiAssistant\Discovery\DiscoveryEngine;
use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Tests\Concerns\BuildsTraces;
use PHPUnit\Framework\TestCase;

/**
 * ADR 0015 §1, rules C3 (a SQL DELETE observed contradicts the static soft-delete proof) and K7 (an UPDATE and no
 * DELETE is a note, never a grant), on the destructive routes of GatewayShop with hand-written observations.
 */
final class SoftDeleteRuntimeRulesTest extends TestCase
{
    use BuildsTraces;

    private const SLUG = 'shop_destructive.destroy_address';

    /**
     * @param  list<array<string, mixed>>  $writes
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function deleteRecord(array $writes, array $override = []): array
    {
        $route = [
            'methods' => ['DELETE'], 'uri' => 'shop/addresses/{address}', 'name' => 'shop.addresses.destroy',
            'action' => 'Fixtures\\GatewayShop\\Http\\Controllers\\ShopDestructiveController@destroyAddress',
            'middleware' => ['web', 'auth'],
            'action_file_sha256' => $this->shopHash('app/Http/Controllers/ShopDestructiveController.php'),
        ];

        $record = $override + $this->record([
            'test' => ['class' => 'Tests\\Feature\\AddressTest', 'method' => 'test_owner_can_delete', 'file' => 'tests/Feature/AddressTest.php', 'line' => 22],
            'route' => $route,
            'status' => 204,
            'bound' => [], 'gates' => [],
            'queries' => $this->queries($writes),
        ]);

        // Authorization observed through the policy, like a real run.
        $record['gates'] = [[
            'ability' => 'delete', 'policy' => 'Fixtures\\GatewayShop\\Policies\\AddressPolicy',
            'policy_file_sha256' => $this->shopHash('app/Policies/AddressPolicy.php'),
            'args' => ['Fixtures\\GatewayShop\\Models\\Address'], 'on_bound' => 'address', 'allowed' => true,
        ]];

        return $record;
    }

    /**
     * @param  list<array<string, mixed>>|null  $records
     */
    private function discover(?array $records): DiscoveryResult
    {
        $base = $this->shopPath();

        return (new DiscoveryEngine(
            new StaticRouteProvider($base, ['routes/web.php', 'routes/destructive.php']),
            CodebaseIndex::build($base, [$base.'/app']),
            $base,
            traces: $records === null ? null : $this->traceSet($records),
        ))->discover();
    }

    private function op(DiscoveryResult $result): BusinessOperation
    {
        return $this->shopOp($result, self::SLUG);
    }

    public function test_without_traces_the_address_delete_is_a_static_soft_delete(): void
    {
        $op = $this->op($this->discover(null));

        self::assertSame('soft', $op->softDelete['verdict']);
        self::assertSame([], $op->softDelete['contradicted_by']);
        self::assertFalse($op->hasConflict());
    }

    public function test_an_observed_sql_delete_contradicts_the_soft_delete_proof(): void
    {
        $result = $this->discover([$this->deleteRecord([['table' => 'addresses', 'verb' => 'delete', 'in_action' => true]])]);
        $op = $this->op($result);

        self::assertSame('contradicted', $op->softDelete['verdict']);
        self::assertSame(['tests/Feature/AddressTest.php:22'], $op->softDelete['contradicted_by']);
        self::assertContains('runtime traces observed a SQL DELETE for this route', $op->softDelete['reasons']);
        self::assertTrue($op->hasConflict());
        $this->assertHasLine($this->dynamicEvidence($op), 'read_write conflict Runtime: a SQL DELETE on addresses was observed for this route in Tests\\Feature\\AddressTest::test_owner_can_delete — contradicts the static soft-delete proof.');
        self::assertContains('C3', $op->dynamic['contradicted_by']);

        // It shows in the report block too, and the operation stays destructive.
        $array = $op->toArray();
        self::assertSame('destructive', $array['kind']);
        self::assertSame('contradicted', $array['soft_delete']['verdict']);
        self::assertSame(['tests/Feature/AddressTest.php:22'], $array['soft_delete']['contradicted_by']);
    }

    public function test_a_delete_on_an_ignored_table_does_not_contradict(): void
    {
        // `sessions` is on the default ignore_write_tables list (framework bookkeeping).
        $result = $this->discover([$this->deleteRecord([['table' => 'sessions', 'verb' => 'delete', 'in_action' => false]])]);

        self::assertSame('soft', $this->op($result)->softDelete['verdict']);
        self::assertFalse($this->op($result)->hasConflict());
    }

    public function test_a_delete_count_the_capped_writes_list_does_not_explain_counts_as_unknown_table(): void
    {
        $record = $this->deleteRecord([]);
        $record['queries']['delete'] = 3;
        $op = $this->op($this->discover([$record]));

        self::assertSame('contradicted', $op->softDelete['verdict']);
        $this->assertHasLine($this->dynamicEvidence($op), 'a SQL DELETE on unknown was observed');
    }

    public function test_an_update_without_a_delete_is_only_a_note(): void
    {
        $op = $this->op($this->discover([$this->deleteRecord([['table' => 'addresses', 'verb' => 'update', 'in_action' => true]])]));

        self::assertSame('soft', $op->softDelete['verdict']);
        self::assertFalse($op->hasConflict());
        $this->assertHasLine($this->dynamicEvidence($op), 'read_write weak_inference Runtime: soft delete observed (UPDATE on addresses, no DELETE).');
        // Never a grant: the verdict, the reasons and the contradictions are unchanged.
        self::assertSame([], $op->softDelete['reasons']);
        self::assertSame([], $op->softDelete['contradicted_by']);
    }

    public function test_an_update_on_another_table_is_no_note(): void
    {
        $op = $this->op($this->discover([$this->deleteRecord([['table' => 'notes', 'verb' => 'update', 'in_action' => true]])]));

        foreach ($this->dynamicEvidence($op) as $line) {
            self::assertStringNotContainsString('soft delete observed', $line);
        }
    }

    public function test_a_stale_observation_contradicts_nothing(): void
    {
        $record = $this->deleteRecord([['table' => 'addresses', 'verb' => 'delete', 'in_action' => true]]);
        $record['route']['action_file_sha256'] = str_repeat('0', 64);
        $op = $this->op($this->discover([$record]));

        self::assertSame('soft', $op->softDelete['verdict']);
        self::assertFalse($op->hasConflict());
    }

    public function test_a_hard_verdict_is_never_touched_by_traces(): void
    {
        $record = $this->deleteRecord([['table' => 'coupons', 'verb' => 'delete', 'in_action' => true]]);
        $record['route']['uri'] = 'shop/coupons/{coupon}';
        $record['route']['action'] = 'Fixtures\\GatewayShop\\Http\\Controllers\\ShopDestructiveController@destroyCoupon';
        $op = $this->shopOp($this->discover([$record]), 'shop_destructive.destroy_coupon');

        self::assertSame('hard', $op->softDelete['verdict']);
        self::assertSame([], $op->softDelete['contradicted_by']);
    }
}
