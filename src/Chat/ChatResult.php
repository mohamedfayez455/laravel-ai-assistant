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
     */
    public function __construct(
        public string $reply,
        public array $messages,
        public array $toolCalls,
        public string $stopReason,
        public array $usage,
        public string $chatId,
    ) {}

    /**
     * The HTTP response shape (no transcript, no tool data).
     *
     * @return array{reply: string, tool_calls: list<array{name: string, status: string}>, chat_id: string}
     */
    public function toArray(): array
    {
        return [
            'reply' => $this->reply,
            'tool_calls' => array_map(static fn (array $c): array => ['name' => $c['name'], 'status' => $c['status']], $this->toolCalls),
            'chat_id' => $this->chatId,
        ];
    }
}
