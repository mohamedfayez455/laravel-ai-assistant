<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Actions defined outside the controller class (base controller, trait, vendor
 * base), services injected into the action, container lookups and `$this`
 * helpers are all followed, and evidence cites the file that defines the code.
 */
final class InheritedActionTest extends TestCase
{
    use DiscoversFixtures;

    private const CRUD = 'app/Http/Controllers/CrudController.php';

    private const VENDOR = 'vendor/acme/crud/src/BaseCrudController.php';

    private DiscoveryResult $result;

    protected function setUp(): void
    {
        parent::setUp();
        $this->result = $this->discoverFixtureOnce('InheritShop', ['routes/web.php']);
    }

    public function test_inherited_destroy_is_analyzed_and_cited_at_the_base_class(): void
    {
        $op = $this->byMethod('destroy', 'orders/{order}');

        self::assertSame(OperationKind::Destructive, $op->kind);
        $this->assertCited($op, EvidenceCategory::Authorization, self::CRUD, "authorize('delete'");
        $this->assertCited($op, EvidenceCategory::SideEffect, self::CRUD, '$order->delete()');

        $entry = $op->evidenceByCategory(EvidenceCategory::EntryPoint)[0]->citations[0];
        self::assertSame(self::CRUD, $entry->file);
        self::assertNotNull($entry->lineStart);
        self::assertNotNull($entry->lineEnd);
    }

    public function test_parent_call_in_an_override_is_followed(): void
    {
        $op = $this->byMethod('update', 'orders/{order}');

        self::assertSame(OperationKind::Write, $op->kind);
        $this->assertCited($op, EvidenceCategory::Authorization, self::CRUD, "authorize('update'");
        $this->assertCited($op, EvidenceCategory::SideEffect, self::CRUD, '$order->update(');
    }

    public function test_trait_action_is_analyzed_and_cited_in_the_trait(): void
    {
        $op = $this->byMethod('archive', 'orders/{order}/archive');

        self::assertSame(OperationKind::Write, $op->kind);
        $this->assertCited($op, EvidenceCategory::Authorization, 'app/Concerns/ArchivesOrders.php', "authorize('archive'");
        $this->assertCited($op, EvidenceCategory::SideEffect, 'app/Concerns/ArchivesOrders.php', '$order->update(');
    }

    public function test_vendor_base_action_is_analyzed_without_executing_it(): void
    {
        $op = $this->byMethod('destroy', 'widgets/{id}');

        self::assertSame(OperationKind::Destructive, $op->kind);
        $this->assertCited($op, EvidenceCategory::Authorization, self::VENDOR, "authorize('delete'");
        $this->assertCited($op, EvidenceCategory::SideEffect, self::VENDOR, '->delete()');

        $entry = $op->evidenceByCategory(EvidenceCategory::EntryPoint)[0]->citations[0];
        self::assertSame(self::VENDOR, $entry->file);
        self::assertNotNull($entry->lineStart);
    }

    public function test_vendor_classes_never_become_operations(): void
    {
        foreach ($this->result->operations as $op) {
            foreach ($op->entryPoints as $entry) {
                self::assertStringStartsWith('Fixtures\\InheritShop\\', (string) $entry->controllerClass);
            }
        }
    }

    public function test_service_injected_into_the_action_is_followed(): void
    {
        $op = $this->byMethod('store', 'orders');

        self::assertSame(OperationKind::Write, $op->kind);
        $this->assertCited($op, EvidenceCategory::SideEffect, 'app/Services/OrderService.php', 'Order::create(');

        // A followed service call is not additionally recorded as a weak write.
        foreach ($op->evidenceByCategory(EvidenceCategory::SideEffect) as $effect) {
            self::assertSame(EvidenceStrength::VerifiedFact, $effect->strength);
        }

        self::assertNotNull($this->findStatement($op, EvidenceCategory::Relation, 'Delegates to OrderService::create()'));
        self::assertContains('quantity', array_map(static fn ($p) => $p->name, $op->parameters));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function containerLookups(): array
    {
        return [
            'app(X::class)' => ['invoice', 'invoices', 'InvoiceService'],
            'App::make(X::class)' => ['audit', 'audits', 'AuditService'],
            'resolve(X::class)' => ['ledger', 'ledger', 'LedgerService'],
        ];
    }

    /** @dataProvider containerLookups */
    #[DataProvider('containerLookups')]
    public function test_container_resolved_service_is_followed(string $method, string $uri, string $service): void
    {
        $op = $this->byMethod($method, $uri);

        self::assertSame(OperationKind::Write, $op->kind);
        $this->assertCited($op, EvidenceCategory::SideEffect, "app/Services/{$service}.php", 'Order::create(');
        self::assertNotNull($this->findStatement($op, EvidenceCategory::Relation, "Delegates to {$service}::"));

        foreach ($op->evidenceByCategory(EvidenceCategory::SideEffect) as $effect) {
            self::assertSame(EvidenceStrength::VerifiedFact, $effect->strength);
        }
    }

    public function test_this_helper_is_followed(): void
    {
        $op = $this->byMethod('refund', 'orders/{order}/refund');

        self::assertSame(OperationKind::Write, $op->kind);
        $this->assertCited($op, EvidenceCategory::Authorization, 'app/Http/Controllers/OrderController.php', "authorize('refund'");
        $this->assertCited($op, EvidenceCategory::SideEffect, 'app/Http/Controllers/OrderController.php', "update(['refunded'");
    }

    public function test_dangling_and_vendor_controllers_have_distinct_skip_reasons(): void
    {
        $reasons = [];
        foreach ($this->result->skippedRoutes as $skipped) {
            $reasons[$skipped['route']] = $skipped['reason'];
        }

        self::assertSame('controller class not found (dangling route)', $reasons['GET ghosts'] ?? null);
        self::assertSame('vendor controller outside scan paths', $reasons['GET external'] ?? null);
    }

    public function test_host_vendor_files_are_never_executed(): void
    {
        // The fake vendor files throw / exit at top level; reaching this point
        // with analysis results proves they were only parsed.
        self::assertNotNull($this->byMethod('destroy', 'widgets/{id}'));
        self::assertStringContainsString(
            "throw new \\RuntimeException('executed')",
            (string) file_get_contents($this->fixtureBase('InheritShop').'/'.self::VENDOR),
        );
    }

    private function byMethod(string $controllerMethod, string $uri): BusinessOperation
    {
        foreach ($this->result->operations as $op) {
            foreach ($op->entryPoints as $entry) {
                if ($entry->controllerMethod === $controllerMethod && $entry->uri === $uri) {
                    return $op;
                }
            }
        }

        self::fail("No operation for {$controllerMethod} {$uri}");
    }

    private function findStatement(BusinessOperation $op, string $category, string $needle): ?string
    {
        foreach ($op->evidenceByCategory($category) as $evidence) {
            if (str_contains($evidence->statement, $needle)) {
                return $evidence->statement;
            }
        }

        return null;
    }

    /** Evidence of the category cites $file at the line containing $needle. */
    private function assertCited(BusinessOperation $op, string $category, string $file, string $needle): void
    {
        $lines = file($this->fixtureBase('InheritShop').'/'.$file, FILE_IGNORE_NEW_LINES) ?: [];
        $expected = null;
        foreach ($lines as $i => $line) {
            if (str_contains($line, $needle)) {
                $expected = $i + 1;

                break;
            }
        }
        self::assertNotNull($expected, "{$needle} not found in {$file}");

        $cited = [];
        foreach ($op->evidenceByCategory($category) as $evidence) {
            foreach ($evidence->citations as $citation) {
                /** @var Citation $citation */
                $cited[] = $citation->file.':'.$citation->lineStart;
            }
        }

        self::assertContains("{$file}:{$expected}", $cited, "{$category} should cite {$file}:{$expected}");
    }
}
