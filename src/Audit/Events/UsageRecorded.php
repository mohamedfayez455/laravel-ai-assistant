<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

/**
 * Dispatched once per chat that sent at least one model call: tokens, counted tokens, scope usage. Counts only,
 * never message text.
 */
final class UsageRecorded
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record) {}
}
