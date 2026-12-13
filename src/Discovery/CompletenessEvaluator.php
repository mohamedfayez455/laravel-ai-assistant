<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

use MohamedFayez\AiAssistant\Domain\Completeness;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Domain\OperationKind;

/**
 * Turns accumulated evidence into the concrete 6-box completeness checklist.
 *
 * Ownership and authorization boxes require STRONG or VERIFIED evidence — a weak
 * signal or a risk warning does not tick them (that would overstate how well the
 * operation's protection is understood).
 */
final class CompletenessEvaluator
{
    public function evaluate(OperationDraft $draft): Completeness
    {
        return new Completeness(
            entry: $this->known($draft, EvidenceCategory::EntryPoint),
            params: $this->known($draft, EvidenceCategory::Parameter) || $draft->parameters !== [],
            authz: $this->strong($draft, EvidenceCategory::Authorization) || $this->strong($draft, EvidenceCategory::Authentication),
            ownership: $this->strong($draft, EvidenceCategory::Ownership),
            risk: $draft->kind !== OperationKind::Unknown,
            tests: $this->known($draft, EvidenceCategory::Test),
        );
    }

    private function known(OperationDraft $draft, string $category): bool
    {
        foreach ($draft->evidenceInCategory($category) as $evidence) {
            if (! $evidence->isUnknown()) {
                return true;
            }
        }

        return false;
    }

    /** Static evidence only: dynamic evidence never ticks the authz/ownership boxes (ADR 0011). */
    private function strong(OperationDraft $draft, string $category): bool
    {
        foreach ($draft->evidenceInCategory($category) as $evidence) {
            if (! $evidence->isDynamic() && in_array($evidence->strength, [EvidenceStrength::VerifiedFact, EvidenceStrength::StrongInference], true)) {
                return true;
            }
        }

        return false;
    }
}
