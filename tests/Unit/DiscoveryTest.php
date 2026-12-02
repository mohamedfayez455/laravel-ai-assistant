<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\TestCase;

final class DiscoveryTest extends TestCase
{
    use DiscoversFixtures;

    public function test_it_discovers_clean_shop_operations(): void
    {
        $result = $this->discoverFixture('CleanShop', ['routes/api.php', 'routes/web.php']);

        $slugs = array_map(static fn ($o) => $o->slug, $result->operations);
        sort($slugs);

        self::assertSame(
            ['order.cancel', 'order.create', 'order.get', 'order.list', 'profile.get'],
            $slugs,
        );
    }

    public function test_it_maps_controllers_and_extracts_route_parameters(): void
    {
        $result = $this->discoverFixture('CleanShop', ['routes/api.php', 'routes/web.php']);
        $op = $this->operation($result, 'order.get');

        self::assertNotNull($op);
        self::assertSame('Fixtures\CleanShop\Http\Controllers\OrderController', $op->entryPoints[0]->controllerClass);
        self::assertSame('show', $op->entryPoints[0]->controllerMethod);

        $names = array_map(static fn ($p) => $p->name, $op->parameters);
        self::assertContains('order', $names);
    }

    public function test_it_extracts_form_request_validation(): void
    {
        $result = $this->discoverFixture('CleanShop', ['routes/api.php', 'routes/web.php']);
        $op = $this->operation($result, 'order.create');
        self::assertNotNull($op);

        $byName = [];
        foreach ($op->parameters as $p) {
            $byName[$p->name] = $p;
        }

        self::assertArrayHasKey('product_id', $byName);
        self::assertSame('integer', $byName['product_id']->type);
        self::assertTrue($byName['product_id']->required);
        self::assertArrayHasKey('note', $byName);
        self::assertFalse($byName['note']->required);
    }

    public function test_it_detects_authentication_middleware(): void
    {
        $result = $this->discoverFixture('CleanShop', ['routes/api.php', 'routes/web.php']);
        $op = $this->operation($result, 'order.get');
        self::assertNotNull($op);

        $auth = $op->evidenceByCategory(EvidenceCategory::Authentication);
        self::assertNotEmpty($auth);
        self::assertSame(EvidenceStrength::VerifiedFact, $auth[0]->strength);
    }

    public function test_it_detects_ownership_scoping(): void
    {
        $result = $this->discoverFixture('CleanShop', ['routes/api.php', 'routes/web.php']);

        $get = $this->operation($result, 'order.get');
        self::assertNotNull($get);
        self::assertTrue($get->completeness->ownership, 'order.get must have ownership evidence');
        self::assertTrue($get->eligibility->readOk);

        $list = $this->operation($result, 'order.list');
        self::assertNotNull($list);
        self::assertTrue($list->completeness->ownership);
    }

    public function test_it_merges_two_routes_into_one_operation(): void
    {
        $result = $this->discoverFixture('CleanShop', ['routes/api.php', 'routes/web.php']);
        $list = $this->operation($result, 'order.list');

        self::assertNotNull($list);
        self::assertCount(2, $list->entryPoints, 'web + api routes share a handler => one operation, two entry points');
        self::assertNotEmpty($list->groupingNotes);
    }

    public function test_it_classifies_read_and_write(): void
    {
        $result = $this->discoverFixture('CleanShop', ['routes/api.php', 'routes/web.php']);

        self::assertSame(OperationKind::Read, $this->operation($result, 'order.list')->kind);
        self::assertSame(OperationKind::Write, $this->operation($result, 'order.create')->kind);
        self::assertSame(OperationKind::Write, $this->operation($result, 'order.cancel')->kind);
    }

    public function test_it_flags_idor_gap_in_legacy_app(): void
    {
        $result = $this->discoverFixture('LegacyShop', ['routes/web.php']);
        $op = $this->operation($result, 'legacy_order.get');

        self::assertNotNull($op);
        self::assertFalse($op->completeness->ownership, 'no ownership scoping present');
        self::assertFalse($op->eligibility->readOk, 'must not be read-eligible with an ownership gap');

        $ownership = $op->evidenceByCategory(EvidenceCategory::Ownership);
        self::assertNotEmpty($ownership);
        self::assertTrue($ownership[0]->isUnknown());
        self::assertStringContainsStringIgnoringCase('IDOR', $ownership[0]->statement);
    }

    public function test_it_detects_get_that_writes_as_conflict(): void
    {
        $result = $this->discoverFixture('LegacyShop', ['routes/web.php']);
        $op = $this->operation($result, 'legacy_order.export');

        self::assertNotNull($op);
        self::assertTrue($op->hasConflict());
    }

    public function test_it_classifies_destructive_operations(): void
    {
        $result = $this->discoverFixture('LegacyShop', ['routes/web.php']);
        $op = $this->operation($result, 'legacy_order.delete');

        self::assertNotNull($op);
        self::assertSame(OperationKind::Destructive, $op->kind);
        self::assertFalse($op->eligibility->writeOk);
    }

    public function test_it_skips_closure_routes_with_a_reason(): void
    {
        $result = $this->discoverFixture('LegacyShop', ['routes/web.php']);

        self::assertNotEmpty($result->skippedRoutes);
        $reasons = array_column($result->skippedRoutes, 'reason');
        self::assertStringContainsStringIgnoringCase('closure', implode(' ', $reasons));
    }

    public function test_every_non_unknown_evidence_has_a_citation(): void
    {
        $result = $this->discoverFixture('CleanShop', ['routes/api.php', 'routes/web.php']);

        foreach ($result->operations as $op) {
            foreach ($op->evidence as $evidence) {
                if (! $evidence->isUnknown()) {
                    self::assertNotEmpty(
                        $evidence->citations,
                        "Evidence '{$evidence->statement}' must cite a source.",
                    );
                }
            }
        }
    }
}
