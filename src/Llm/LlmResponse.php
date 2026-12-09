<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Llm;

final class LlmResponse
{
    public const END_TURN = 'end_turn';

    public const TOOL_USE = 'tool_use';

    public const MAX_TOKENS = 'max_tokens';

    public const REFUSAL = 'refusal';

    public const OTHER = 'other';

    /**
     * @param  list<array<string, mixed>>  $content  Provider content blocks, kept unchanged.
     * @param  string  $stopReason  end_turn | tool_use | max_tokens | refusal | other
     * @param  array<string, int>  $usage
     */
    public function __construct(
        public array $content,
        public string $stopReason,
        public array $usage = [],
    ) {}

    /**
     * @param  array<string, int>  $usage
     */
    public static function text(string $text, array $usage = []): self
    {
        return new self([Message::textBlock($text)], self::END_TURN, $usage);
    }

    /**
     * @param  list<array{id: string, name: string, input: array<string, mixed>}>  $calls
     * @param  array<string, int>  $usage
     */
    public static function toolUse(array $calls, ?string $text = null, array $usage = []): self
    {
        $blocks = $text !== null ? [Message::textBlock($text)] : [];

        foreach ($calls as $call) {
            $blocks[] = ['type' => 'tool_use', 'id' => $call['id'], 'name' => $call['name'], 'input' => $call['input']];
        }

        return new self($blocks, self::TOOL_USE, $usage);
    }

    public function textContent(): string
    {
        return (new Message('assistant', $this->content))->text();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toolUses(): array
    {
        return array_values(array_filter(
            $this->content,
            static fn ($block): bool => is_array($block) && ($block['type'] ?? null) === 'tool_use',
        ));
    }
}
