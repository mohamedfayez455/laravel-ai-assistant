<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;

/**
 * Shared, read-only context handed to every analyzer.
 */
final class AnalysisContext
{
    public function __construct(
        public readonly CodebaseIndex $index,
        public readonly string $basePath,
    ) {}
}
