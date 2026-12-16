<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

/**
 * Dispatched whenever a guardrail trips (budget, rate limit, loop guard, store, tenant). No message text, no tool
 * arguments.
 */
final class GuardrailTripped
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record) {}
}
