<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

/**
 * Dispatched when a chat() call finishes. Carries counts only, never message text.
 */
final class ChatCompleted
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record) {}
}
