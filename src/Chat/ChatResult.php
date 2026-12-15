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
    ) {}

    /**
     * The HTTP response shape (no transcript, no tool data).
     *
     * `sources` is present only when a knowledge search returned excerpts, `pending_confirmations` only when
     * the model proposed a write.
     *
     * @return array{reply: string, tool_calls: list<array{name: string, status: string}>, chat_id: string, sources?: list<array{ref: string, source: string, title: string, heading: string}>, pending_confirmations?: list<array<string, mixed>>}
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

        return $out;
    }
}
