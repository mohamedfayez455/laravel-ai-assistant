<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis\Contracts;

use MohamedFayez\AiAssistant\Analysis\RouteDefinition;

/**
 * Supplies the route table to analyze. Implementations must be read-only and
 * must never dispatch a request.
 */
interface RouteProvider
{
    /**
     * @return list<RouteDefinition>
     */
    public function routes(): array;
}
