<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\RouteDefinition;

/**
 * Shared, read-only context handed to every analyzer.
 */
final class AnalysisContext
{
    public AdapterConfig $adapters;

    public function __construct(
        public CodebaseIndex $index,
        public string $basePath,
        /** @var list<RouteDefinition> Every discovered route (lets analyzers resolve the most specific match). */
        public array $routes = [],
        ?AdapterConfig $adapters = null,
    ) {
        $this->adapters = $adapters ?? new AdapterConfig;
    }
}
