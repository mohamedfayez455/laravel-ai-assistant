<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

use MohamedFayez\AiAssistant\Domain\Completeness;
use MohamedFayez\AiAssistant\Domain\Eligibility;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Domain\OperationKind;

/**
 * Advisory eligibility: would this operation be a safe candidate to expose later
 * as a read or write tool? The MVP exposes nothing; this only explains, per
 * operation, WHY it is or isn't a safe candidate.
 *
 * The ownership and authorization gates require STRONG or VERIFIED evidence AND
 * the absence of any Unknown/Conflict in that category. That second clause is
 * what prevents a merged operation (one safe handler + one unsafe handler) from
 * masking a gap: if any merged path left an IDOR-style Unknown, the gate fails.
 */
final class EligibilityEvaluator
{
    /** The two sentences of the tests box (the write gate treats these as "sign-off may stand in"). */
    public const REASON_TESTS_WEAK = 'Test evidence is only a class reference (weak) — no test calls the route, URI or action.';

    public const REASON_TESTS_NONE = 'No test coverage reference found.';

    /** The sentence of a write_ok operation. */
    public const REASON_WRITE_OK = 'Write with ownership, authorization, tests, and no conflicts (still requires human sign-off before exposure).';

    public function evaluate(OperationDraft $draft, Completeness $completeness): Eligibility
    {
        $hasConflict = $this->hasConflict($draft);
        $ownershipKnown = $this->strong($draft, EvidenceCategory::Ownership) && ! $this->doubtful($draft, EvidenceCategory::Ownership);
        $authzKnown = $this->strong($draft, EvidenceCategory::Authorization) && ! $this->doubtful($draft, EvidenceCategory::Authorization);

        // READ eligibility.
        $readReasons = [];
        if ($draft->kind !== OperationKind::Read) {
            $readReasons[] = 'Not classified as a read operation (kind: '.$draft->kind.').';
        }
        if (! $ownershipKnown) {
            $readReasons[] = 'No strong ownership scoping evidence — cannot confirm it only returns the caller\'s own data.';
        }
        if ($hasConflict) {
            $readReasons[] = 'Has an unresolved conflict.';
        }
        $readOk = $readReasons === [];
        if ($readOk) {
            $readReasons[] = 'Read, strongly ownership-scoped, no conflicts.';
        }

        // WRITE eligibility (strict).
        $writeReasons = [];
        if (! OperationKind::isWrite($draft->kind)) {
            $writeReasons[] = 'Not a write/destructive operation.';
        }
        if (! $ownershipKnown) {
            $writeReasons[] = 'No strong ownership scoping evidence.';
        }
        if (! $authzKnown) {
            $writeReasons[] = 'No strong in-code authorization (authorize()/Gate/can) on the path.';
        }
        if (! $this->strong($draft, EvidenceCategory::Test)) {
            // Static test evidence only: a runtime observation must not change the wording (or any verdict).
            $writeReasons[] = $this->staticKnown($draft, EvidenceCategory::Test)
                ? self::REASON_TESTS_WEAK
                : self::REASON_TESTS_NONE;
        }
        if ($hasConflict) {
            $writeReasons[] = 'Has an unresolved conflict.';
        }
        $writeOk = $writeReasons === [];
        if ($writeOk) {
            $writeReasons[] = self::REASON_WRITE_OK;
        }

        return new Eligibility($readOk, $writeOk, $readReasons, $writeReasons);
    }

    private function hasConflict(OperationDraft $draft): bool
    {
        foreach ($draft->evidence as $evidence) {
            if ($evidence->isConflict()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strong or verified STATIC evidence present in the category. Dynamic evidence
     * never satisfies a gate (ADR 0011): it can only add doubt.
     */
    private function strong(OperationDraft $draft, string $category): bool
    {
        foreach ($draft->evidenceInCategory($category) as $evidence) {
            if (! $evidence->isDynamic() && in_array($evidence->strength, [EvidenceStrength::VerifiedFact, EvidenceStrength::StrongInference], true)) {
                return true;
            }
        }

        return false;
    }

    /** Any non-Unknown STATIC evidence in the category. */
    private function staticKnown(OperationDraft $draft, string $category): bool
    {
        foreach ($draft->evidenceInCategory($category) as $evidence) {
            if (! $evidence->isDynamic() && ! $evidence->isUnknown()) {
                return true;
            }
        }

        return false;
    }

    /** Any Unknown or Conflict evidence present in the category (a doubt we must not mask). */
    private function doubtful(OperationDraft $draft, string $category): bool
    {
        foreach ($draft->evidenceInCategory($category) as $evidence) {
            if ($evidence->isUnknown() || $evidence->isConflict()) {
                return true;
            }
        }

        return false;
    }
}
