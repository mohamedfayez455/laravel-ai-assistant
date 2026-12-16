<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Log;
use MohamedFayez\AiAssistant\Audit\Events\ChatCompleted;
use MohamedFayez\AiAssistant\Audit\Events\DestructiveBlocked;
use MohamedFayez\AiAssistant\Audit\Events\GuardrailTripped;
use MohamedFayez\AiAssistant\Audit\Events\KnowledgeIndexed;
use MohamedFayez\AiAssistant\Audit\Events\KnowledgeSearched;
use MohamedFayez\AiAssistant\Audit\Events\ReviewActionRecorded;
use MohamedFayez\AiAssistant\Audit\Events\ToolExecuted;
use MohamedFayez\AiAssistant\Audit\Events\ToolsPublished;
use MohamedFayez\AiAssistant\Audit\Events\UsageRecorded;
use MohamedFayez\AiAssistant\Audit\Events\UsageReset;
use MohamedFayez\AiAssistant\Audit\Events\WriteCancelled;
use MohamedFayez\AiAssistant\Audit\Events\WriteConfirmed;
use MohamedFayez\AiAssistant\Audit\Events\WriteExecuted;
use MohamedFayez\AiAssistant\Audit\Events\WriteExpired;
use MohamedFayez\AiAssistant\Audit\Events\WriteProposed;
use MohamedFayez\AiAssistant\Audit\Events\WriteRefused;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationView;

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
     * @param  array<string, mixed>  $record  chat_id, user_id, guard, tenant, day, timezone, calls, tokens, counted, estimated_cost, currency, scopes, metered, tools_available, tools_offered, ranked
     */
    public function usageRecorded(array $record): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.usage_recorded', $record);
            } catch (\Throwable) {
                // Auditing must not break chat.
            }
        }

        try {
            $this->events?->dispatch(new UsageRecorded($record));
        } catch (\Throwable) {
            // A failing host listener must not break chat.
        }
    }

    /**
     * @param  array<string, mixed>  $record  chat_id, user_id, guard, tenant, guardrail, reason, scope, tool, mode, at
     */
    public function guardrailTripped(array $record): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.guardrail_tripped', $record);
            } catch (\Throwable) {
                // Auditing must not break chat.
            }
        }

        try {
            $this->events?->dispatch(new GuardrailTripped($record));
        } catch (\Throwable) {
            // A failing host listener must not break chat.
        }
    }

    /**
     * @param  array<string, mixed>  $record  scope, subject, day, previous_used, via
     */
    public function usageReset(array $record): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.usage_reset', $record);
            } catch (\Throwable) {
                // Auditing must not break the caller.
            }
        }

        try {
            $this->events?->dispatch(new UsageReset($record));
        } catch (\Throwable) {
            // A failing host listener must not break the caller.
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

    /**
     * @param  array<string, mixed>  $record  confirmation_id, chat_id, user_id, guard, tenant, tool, slug, tool_hash, manifest_hash, method, uri, fields (names), payload_hmac, tests_signed_off, expires_at. Never a payload value.
     */
    public function writeProposed(array $record, ?ConfirmationView $confirmation = null): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.write_proposed', $record);
            } catch (\Throwable) {
                // Auditing must not break a confirmation.
            }
        }

        try {
            $this->events?->dispatch(new WriteProposed($record, $confirmation));
        } catch (\Throwable) {
            // A failing host listener must not break a confirmation either.
        }
    }

    /**
     * @param  array<string, mixed>  $record  confirmation_id, user_id, guard, tool, slug, waited_ms. Never a payload value.
     */
    public function writeConfirmed(array $record, ?ConfirmationView $confirmation = null): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.write_confirmed', $record);
            } catch (\Throwable) {
                // Auditing must not break a confirmation.
            }
        }

        try {
            $this->events?->dispatch(new WriteConfirmed($record, $confirmation));
        } catch (\Throwable) {
            // A failing host listener must not break a confirmation either.
        }
    }

    /**
     * @param  array<string, mixed>  $record  confirmation_id, user_id, tool, slug, status, http_status, performed, duration_ms, response_bytes, truncated. Never a payload value.
     */
    public function writeExecuted(array $record, ?ConfirmationView $confirmation = null): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.write_executed', $record);
            } catch (\Throwable) {
                // Auditing must not break a confirmation.
            }
        }

        try {
            $this->events?->dispatch(new WriteExecuted($record, $confirmation));
        } catch (\Throwable) {
            // A failing host listener must not break a confirmation either.
        }
    }

    /**
     * @param  array<string, mixed>  $record  confirmation_id, user_id, via. Never a payload value.
     */
    public function writeCancelled(array $record, ?ConfirmationView $confirmation = null): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.write_cancelled', $record);
            } catch (\Throwable) {
                // Auditing must not break a confirmation.
            }
        }

        try {
            $this->events?->dispatch(new WriteCancelled($record, $confirmation));
        } catch (\Throwable) {
            // A failing host listener must not break a confirmation either.
        }
    }

    /**
     * @param  array<string, mixed>  $record  confirmation_id, user_id, expired_at. Never a payload value.
     */
    public function writeExpired(array $record, ?ConfirmationView $confirmation = null): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.write_expired', $record);
            } catch (\Throwable) {
                // Auditing must not break a confirmation.
            }
        }

        try {
            $this->events?->dispatch(new WriteExpired($record, $confirmation));
        } catch (\Throwable) {
            // A failing host listener must not break a confirmation either.
        }
    }

    /**
     * @param  array<string, mixed>  $record  confirmation_id (or null), user_id, reason. Never a payload value.
     */
    public function writeRefused(array $record): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->info('ai_assistant.write_refused', $record);
            } catch (\Throwable) {
                // Auditing must not break a confirmation.
            }
        }

        try {
            $this->events?->dispatch(new WriteRefused($record));
        } catch (\Throwable) {
            // A failing host listener must not break a confirmation either.
        }
    }

    /**
     * @param  array<string, mixed>  $record  confirmation_id, user_id, tool, slug, model, violation (non_soft_model, force_delete, second_delete, subclass_override, sql_delete), table, blocked, suspended. Never a payload value.
     */
    public function destructiveBlocked(array $record, ?ConfirmationView $confirmation = null): void
    {
        if ($this->enabled) {
            try {
                Log::channel($this->channel)->warning('ai_assistant.destructive_blocked', $record);
            } catch (\Throwable) {
                // Auditing must not break a confirmation.
            }
        }

        try {
            $this->events?->dispatch(new DestructiveBlocked($record, $confirmation));
        } catch (\Throwable) {
            // A failing host listener must not break a confirmation either.
        }
    }
}
