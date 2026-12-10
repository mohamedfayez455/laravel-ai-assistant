<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

/**
 * Dispatched after every review action (override edits, rollback bookkeeping)
 * so hosts can persist it. Carries field changes and the actor, never tool arguments.
 */
final class ReviewActionRecorded
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record) {}
}
