<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Log;
use MohamedFayez\AiAssistant\Audit\Events\ChatCompleted;
use MohamedFayez\AiAssistant\Audit\Events\KnowledgeIndexed;
use MohamedFayez\AiAssistant\Audit\Events\KnowledgeSearched;
use MohamedFayez\AiAssistant\Audit\Events\ReviewActionRecorded;
use MohamedFayez\AiAssistant\Audit\Events\ToolExecuted;
use MohamedFayez\AiAssistant\Audit\Events\ToolsPublished;

/**
 * One log record per tool execution, review action and publish. Never contains the response body, and a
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

    /**
     * @param  array<string, mixed>  $record  action, slug, actor, actor_source, actor_verified, changes, reason, note, at
     */
    public function reviewAction(array $record): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.review_action', $record);
            } catch (\Throwable) {
                // Logging is best-effort (the journal is not).
            }
        }

        try {
            $this->events?->dispatch(new ReviewActionRecorded($record));
        } catch (\Throwable) {
            // A failing host listener must not fail the action.
        }
    }

    /**
     * @param  array<string, mixed>  $record  action, version, parent_version, rolled_back_from, manifest_hash, actor, tools, added, removed, changed, forced, findings, overrides_sha256
     */
    public function toolsPublished(array $record): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.tools_published', $record);
            } catch (\Throwable) {
                // Logging is best-effort (the journal is not).
            }
        }

        try {
            $this->events?->dispatch(new ToolsPublished($record));
        } catch (\Throwable) {
            // A failing host listener must not fail the publish.
        }
    }

    /**
     * @param  array<string, mixed>  $record  chat_id, user_id, guard, tenant, via, status, query_terms, results, refs, partitions, duration_ms (and query only with knowledge.log_queries)
     */
    public function knowledgeSearched(array $record): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.knowledge_searched', $record);
            } catch (\Throwable) {
                // Auditing must not break a search.
            }
        }

        try {
            $this->events?->dispatch(new KnowledgeSearched($record));
        } catch (\Throwable) {
            // A failing host listener must not break a search.
        }
    }

    /**
     * @param  array<string, mixed>  $record  partitions_rebuilt, partitions_unchanged, partitions_removed, documents, chunks, skipped (by reason)
     */
    public function knowledgeIndexed(array $record): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.knowledge_indexed', $record);
            } catch (\Throwable) {
                // Logging is best-effort.
            }
        }

        try {
            $this->events?->dispatch(new KnowledgeIndexed($record));
        } catch (\Throwable) {
            // A failing host listener must not fail the index run.
        }
    }
}
