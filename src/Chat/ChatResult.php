<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Chat;

/**
 * The outcome of one chat() call. `messages` is the full transcript (the host
 * persists it if it wants to continue the conversation); the package stores nothing.
 */
final class ChatResult
{
    /**
     * @param  list<array{role: string, content: list<array<string, mixed>>}>  $messages
     * @param  list<array{name: string, status: string, ms: int}>  $toolCalls
     * @param  array<string, int>  $usage
     * @param  list<array{ref: string, source: string, title: string, heading: string}>  $sources  excerpts returned by search_knowledge during the chat
     * @param  list<array<string, mixed>>  $pendingConfirmations  `PendingConfirmation::toPublicArray()` of every write the model proposed (nothing was executed)
     * @param  array{status: string, scope: ?string, retry_after: ?int, before_model: bool}|null  $guardrail  set when a guardrail stopped the chat (ADR 0014); scope is `user` or `shared`
     */
    public function __construct(
        public string $reply,
        public array $messages,
        public array $toolCalls,
        public string $stopReason,
        public array $usage,
        public string $chatId,
        public array $sources = [],
        public array $pendingConfirmations = [],
        public ?array $guardrail = null,
    ) {}

    /**
     * The HTTP response shape (no transcript, no tool data).
     *
     * `sources` is present only when a knowledge search returned excerpts, `pending_confirmations` only when
     * the model proposed a write, `guardrail` only when a guardrail stopped the chat.
     *
     * @return array{reply: string, tool_calls: list<array{name: string, status: string}>, chat_id: string, sources?: list<array{ref: string, source: string, title: string, heading: string}>, pending_confirmations?: list<array<string, mixed>>, guardrail?: array{status: string, scope?: string, retry_after?: int}}
     */
    public function toArray(): array
    {
        $out = [
            'reply' => $this->reply,
            'tool_calls' => array_map(static fn (array $c): array => ['name' => $c['name'], 'status' => $c['status']], $this->toolCalls),
            'chat_id' => $this->chatId,
        ];

        if ($this->sources !== []) {
            $out['sources'] = $this->sources;
        }

        if ($this->pendingConfirmations !== []) {
            $out['pending_confirmations'] = $this->pendingConfirmations;
        }

        if ($this->guardrail !== null) {
            $guardrail = ['status' => $this->guardrail['status']];

            if (($this->guardrail['scope'] ?? null) !== null) {
                $guardrail['scope'] = $this->guardrail['scope'];
            }

            if (($this->guardrail['retry_after'] ?? null) !== null) {
                $guardrail['retry_after'] = $this->guardrail['retry_after'];
            }

            $out['guardrail'] = $guardrail;
        }

        return $out;
    }
}
