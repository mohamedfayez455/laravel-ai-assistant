<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

/**
 * Dispatched after every tool execution so hosts can persist it (the package
 * has no database). Carries the audit record, never the response body.
 */
final class ToolExecuted
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record) {}
}
