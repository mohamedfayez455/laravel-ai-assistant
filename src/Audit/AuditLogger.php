<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Log;
use MohamedFayez\AiAssistant\Audit\Events\ChatCompleted;
use MohamedFayez\AiAssistant\Audit\Events\ToolExecuted;

/**
 * One log record per tool execution. Never contains the response body, and a
 * failure to log can never fail the tool call.
 */
final class AuditLogger
{
    public function __construct(
        private bool $enabled,
        private ?string $channel,
        private ?Dispatcher $events = null,
    ) {}

    /**
     * @param  array<string, mixed>  $record
     */
    public function toolExecuted(array $record): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.tool_executed', $record);
            } catch (\Throwable) {
                // Auditing must not break execution.
            }
        }

        try {
            $this->events?->dispatch(new ToolExecuted($record));
        } catch (\Throwable) {
            // A failing host listener must not break execution either.
        }
    }

    /**
     * @param  array<string, mixed>  $record  chat_id, user_id, iterations, tool_calls, stop_reason, usage
     */
    public function chatCompleted(array $record): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.chat_completed', $record);
            } catch (\Throwable) {
                // Auditing must not break chat.
            }
        }

        try {
            $this->events?->dispatch(new ChatCompleted($record));
        } catch (\Throwable) {
            // A failing host listener must not break chat.
        }
    }
}
