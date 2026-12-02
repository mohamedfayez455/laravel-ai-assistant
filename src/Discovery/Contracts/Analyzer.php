<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Contracts;

use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;

/**
 * Enriches an operation draft with evidence. Analyzers must be deterministic
 * and read-only. They add evidence; they never remove other analyzers' findings
 * (that is how conflicts stay visible).
 */
interface Analyzer
{
    public function analyze(OperationDraft $draft, AnalysisContext $context): void;
}
