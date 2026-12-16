<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

use MohamedFayez\AiAssistant\Llm\LlmRequest;

/**
 * Counts model tokens for budgets (ADR 0014 section 1). Pure.
 */
final class TokenCounter
{
    /** UTF-8 bytes per token assumed for the input estimate: conservative for English, about right for Arabic. */
    private const BYTES_PER_TOKEN = 3;

    /** Dense JSON (tool results) tokenizes at about 1.5 to 2 bytes per token: assume 2 for tool_result blocks. */
    private const TOOL_RESULT_BYTES_PER_TOKEN = 2;

    private const KEYS = [
        'input' => 'input_tokens',
        'output' => 'output_tokens',
        'cache_creation' => 'cache_creation_input_tokens',
        'cache_read' => 'cache_read_input_tokens',
    ];

    public function __construct(private GuardrailConfig $config) {}

    /**
     * Raw token counts by type (a missing, non-numeric or negative value is 0).
     *
     * @param  array<string, mixed>  $usage
     * @return array{input: int, output: int, cache_creation: int, cache_read: int}
     */
    public function tokens(array $usage): array
    {
        $out = ['input' => 0, 'output' => 0, 'cache_creation' => 0, 'cache_read' => 0];

        foreach (self::KEYS as $type => $key) {
            $value = $usage[$key] ?? 0;
            $out[$type] = (is_int($value) || is_float($value)) && $value > 0 ? (int) $value : 0;
        }

        return $out;
    }

    /**
     * Does the usage report any of the four counted keys? Without one the call is charged its reservation.
     *
     * @param  array<string, mixed>  $usage
     */
    public function hasUsage(array $usage): bool
    {
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $usage)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ceil(sum(weight * tokens)).
     *
     * @param  array<string, mixed>  $usage
     */
    public function counted(array $usage): int
    {
        $sum = 0.0;
        $weights = $this->config->weights();

        foreach ($this->tokens($usage) as $type => $tokens) {
            $sum += ($weights[$type] ?? 1.0) * $tokens;
        }

        // Rounding first: 0.1 * 1000 must not become 101.
        return (int) ceil(round($sum, 6));
    }

    /**
     * Estimated cost in micro-units of the currency, from RAW token counts (display only). 0 without pricing.
     *
     * @param  array<string, mixed>  $usage
     */
    public function costMicros(array $usage): int
    {
        $micros = 0;
        $prices = $this->config->prices();

        foreach ($this->tokens($usage) as $type => $tokens) {
            if (($prices[$type] ?? null) !== null) {
                $micros += (int) round($tokens * $prices[$type]);
            }
        }

        return $micros;
    }

    /**
     * The input tokens a request will use, estimated: the canonical payload size, but never less than everything the
     * previous call already consumed (a later call re-sends at least that).
     *
     * @param  array<string, mixed>|null  $previousUsage
     */
    public function estimateInput(LlmRequest $request, ?array $previousUsage = null): int
    {
        $tools = [];
        foreach ($request->tools as $tool) {
            $array = $tool->toArray();
            $tools[] = ['name' => $array['name'] ?? '', 'description' => $array['description'] ?? '', 'input_schema' => $array['input_schema'] ?? []];
        }

        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR;
        $messages = array_map(static fn ($m): array => $m->toArray(), $request->messages);

        $json = (string) json_encode(['system' => $request->system, 'messages' => $messages, 'tools' => $tools], $flags);

        // The bytes that come from tool_result blocks are counted at the denser rate.
        $dense = 0;
        foreach ($messages as $message) {
            $content = $message['content'] ?? null;

            if (! is_array($content)) {
                continue;
            }

            foreach ($content as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'tool_result') {
                    $dense += strlen((string) json_encode($block, $flags));
                }
            }
        }

        $dense = min($dense, strlen($json));
        $estimate = (int) ceil((strlen($json) - $dense) / self::BYTES_PER_TOKEN + $dense / self::TOOL_RESULT_BYTES_PER_TOKEN);

        if ($previousUsage !== null) {
            $estimate = max($estimate, array_sum($this->tokens($previousUsage)));
        }

        return $estimate;
    }
}
