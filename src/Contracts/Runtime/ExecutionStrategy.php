<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Contracts\Runtime;

use MohamedFayez\AiAssistant\Execution\ToolResult;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;

/**
 * Runs one published tool. Implementations must report every failure as a
 * ToolResult, never throw to the model loop.
 */
interface ExecutionStrategy
{
    public function supports(ToolDefinition $tool): bool;

    /**
     * @param  array<string, mixed>  $args  Already validated against the tool's input schema.
     */
    public function execute(ToolDefinition $tool, array $args, AuthContext $ctx): ToolResult;
}
