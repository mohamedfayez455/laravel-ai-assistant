<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Llm;

/**
 * One conversation turn: a role ('user' | 'assistant') and a list of content
 * blocks, each one of
 *   {type: text, text}
 *   {type: tool_use, id, name, input}
 *   {type: tool_result, tool_use_id, content, is_error}
 */
final class Message
{
    /**
     * @param  list<array<string, mixed>>  $content
     */
    public function __construct(public string $role, public array $content) {}

    public static function user(string $text): self
    {
        return new self('user', [self::textBlock($text)]);
    }

    public static function assistant(string $text): self
    {
        return new self('assistant', [self::textBlock($text)]);
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     */
    public static function assistantBlocks(array $blocks): self
    {
        return new self('assistant', $blocks);
    }

    /**
     * @param  list<array<string, mixed>>  $results  tool_result blocks
     */
    public static function toolResults(array $results): self
    {
        return new self('user', $results);
    }

    /**
     * @return array{type: string, text: string}
     */
    public static function textBlock(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }

    /**
     * @return array{type: string, tool_use_id: string, content: string, is_error: bool}
     */
    public static function toolResultBlock(string $toolUseId, string $content, bool $isError): array
    {
        return ['type' => 'tool_result', 'tool_use_id' => $toolUseId, 'content' => $content, 'is_error' => $isError];
    }

    /**
     * Build from `['role' => 'user'|'assistant', 'content' => string|list<block>]`.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws \InvalidArgumentException
     */
    public static function fromArray(array $data): self
    {
        $role = $data['role'] ?? null;
        $content = $data['content'] ?? null;

        if (! in_array($role, ['user', 'assistant'], true)) {
            throw new \InvalidArgumentException('Message role must be "user" or "assistant".');
        }

        if (is_string($content)) {
            return new self($role, [self::textBlock($content)]);
        }

        if (! is_array($content) || $content === []) {
            throw new \InvalidArgumentException('Message content must be a string or a list of blocks.');
        }

        foreach ($content as $block) {
            if (! is_array($block) || ! is_string($block['type'] ?? null)) {
                throw new \InvalidArgumentException('Message content blocks must have a type.');
            }
        }

        return new self($role, array_values($content));
    }

    /**
     * Build a message from UNTRUSTED client input (a chat request body): only
     * user/assistant roles survive, only plain text is kept, and every other
     * block (tool_use, tool_result, ...) is stripped, so a client can never forge
     * tool calls or results.
     *
     * @param  array<string, mixed>  $data
     * @return self|null null when the message is dropped (another role, or no text left)
     *
     * @throws \InvalidArgumentException when the content is neither a string nor a block list, or is not valid UTF-8
     */
    public static function fromClient(array $data): ?self
    {
        $role = $data['role'] ?? null;

        if (! in_array($role, ['user', 'assistant'], true)) {
            return null;
        }

        $content = $data['content'] ?? null;
        $text = '';

        if (is_string($content)) {
            $text = $content;
        } elseif (is_array($content)) {
            foreach ($content as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                    $text .= $block['text'];
                }
            }
        } else {
            throw new \InvalidArgumentException('Message content must be a string.');
        }

        if (preg_match('//u', $text) !== 1) {
            throw new \InvalidArgumentException('Message content must be valid UTF-8.');
        }

        return $text === '' ? null : new self($role, [self::textBlock($text)]);
    }

    /**
     * The concatenated text blocks.
     */
    public function text(): string
    {
        $text = '';
        foreach ($this->content as $block) {
            if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        return $text;
    }

    /**
     * @return array{role: string, content: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['role' => $this->role, 'content' => $this->content];
    }
}
