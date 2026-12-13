<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Discovery\CompletenessEvaluator;
use MohamedFayez\AiAssistant\Discovery\EligibilityEvaluator;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceSource;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use MohamedFayez\AiAssistant\Review\EvidenceDigest;
use PHPUnit\Framework\TestCase;

/**
 * The invariant of ADR 0011: dynamic evidence can only add doubt, never satisfy a gate.
 */
final class DynamicEvidenceInvariantTest extends TestCase
{
    private function cite(): array
    {
        return [new Citation('tests/Feature/OrderTest.php', 'Tests\\OrderTest', 'test_x', 41)];
    }

    private function dynamic(string $category, string $strength, string $statement = 'runtime'): Evidence
    {
        return new Evidence($category, $strength, $statement, $strength === EvidenceStrength::Unknown ? [] : $this->cite(), EvidenceSource::Dynamic);
    }

    private function draft(string $kind = OperationKind::Read): OperationDraft
    {
        $draft = new OperationDraft('orders.show');
        $draft->kind = $kind;

        return $draft;
    }

    public function test_source_defaults_to_static_and_serializes_without_a_source_key(): void
    {
        $evidence = Evidence::strong(EvidenceCategory::Ownership, 'scoped', $this->cite());

        self::assertSame(EvidenceSource::Static, $evidence->source);
        self::assertFalse($evidence->isDynamic());
        self::assertArrayNotHasKey('source', $evidence->toArray());
    }

    public function test_dynamic_evidence_serializes_its_source(): void
    {
        $evidence = $this->dynamic(EvidenceCategory::Test, EvidenceStrength::StrongInference);

        self::assertTrue($evidence->isDynamic());
        self::assertSame('dynamic', $evidence->toArray()['source']);
    }

    public function test_unknown_source_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Evidence(EvidenceCategory::Test, EvidenceStrength::Unknown, 'x', [], 'runtime');
    }

    public function test_dynamic_evidence_cannot_make_a_read_ok(): void
    {
        $draft = $this->draft();
        $draft->addEvidence($this->dynamic(EvidenceCategory::Ownership, EvidenceStrength::StrongInference));
        $draft->addEvidence($this->dynamic(EvidenceCategory::Authorization, EvidenceStrength::VerifiedFact));

        $completeness = (new CompletenessEvaluator)->evaluate($draft);
        $eligibility = (new EligibilityEvaluator)->evaluate($draft, $completeness);

        self::assertFalse($eligibility->readOk);
        self::assertFalse($completeness->ownership);
        self::assertFalse($completeness->authz);
    }

    public function test_static_evidence_still_satisfies_the_gate_and_dynamic_does_not_change_it(): void
    {
        $draft = $this->draft();
        $draft->addEvidence(Evidence::strong(EvidenceCategory::Ownership, 'scoped', $this->cite()));
        $draft->addEvidence($this->dynamic(EvidenceCategory::Ownership, EvidenceStrength::StrongInference));
        $draft->addEvidence($this->dynamic(EvidenceCategory::ReadWrite, EvidenceStrength::StrongInference));

        $completeness = (new CompletenessEvaluator)->evaluate($draft);

        self::assertTrue($completeness->ownership);
        self::assertTrue((new EligibilityEvaluator)->evaluate($draft, $completeness)->readOk);
    }

    public function test_dynamic_doubt_and_conflict_count_against_eligibility(): void
    {
        $doubt = $this->draft();
        $doubt->addEvidence(Evidence::strong(EvidenceCategory::Ownership, 'scoped', $this->cite()));
        $doubt->addEvidence($this->dynamic(EvidenceCategory::Ownership, EvidenceStrength::Unknown, 'unclear at runtime'));
        self::assertFalse((new EligibilityEvaluator)->evaluate($doubt, (new CompletenessEvaluator)->evaluate($doubt))->readOk);

        $conflict = $this->draft();
        $conflict->addEvidence(Evidence::strong(EvidenceCategory::Ownership, 'scoped', $this->cite()));
        $conflict->addEvidence($this->dynamic(EvidenceCategory::ReadWrite, EvidenceStrength::Conflict, 'GET wrote'));
        self::assertFalse((new EligibilityEvaluator)->evaluate($conflict, (new CompletenessEvaluator)->evaluate($conflict))->readOk);
    }

    public function test_dynamic_test_evidence_ticks_the_tests_box_but_not_the_write_test_clause(): void
    {
        $draft = $this->draft(OperationKind::Write);
        $draft->addEvidence(Evidence::strong(EvidenceCategory::Ownership, 'scoped', $this->cite()));
        $draft->addEvidence(Evidence::strong(EvidenceCategory::Authorization, 'authorize()', $this->cite()));
        $draft->addEvidence($this->dynamic(EvidenceCategory::Test, EvidenceStrength::StrongInference));

        $completeness = (new CompletenessEvaluator)->evaluate($draft);

        self::assertTrue($completeness->tests);
        self::assertFalse((new EligibilityEvaluator)->evaluate($draft, $completeness)->writeOk);
    }

    public function test_digest_ignores_dynamic_items(): void
    {
        $static = ['category' => 'ownership', 'strength' => 'strong_inference', 'statement' => 'scoped', 'citations' => []];
        $dynamic = ['category' => 'ownership', 'strength' => 'strong_inference', 'statement' => 'Runtime: denied', 'citations' => [], 'source' => 'dynamic'];
        $op = ['kind' => 'read', 'has_conflict' => false, 'eligibility' => ['read_reasons' => ['ok']]];

        $digest = new EvidenceDigest;

        self::assertSame(
            $digest->of($op + ['evidence' => [$static]]),
            $digest->of($op + ['evidence' => [$static, $dynamic]]),
        );
    }
}
