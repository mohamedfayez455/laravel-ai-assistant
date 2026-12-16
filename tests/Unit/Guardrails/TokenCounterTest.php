<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Guardrails;

use MohamedFayez\AiAssistant\Guardrails\GuardrailConfig;
use MohamedFayez\AiAssistant\Guardrails\TokenCounter;
use MohamedFayez\AiAssistant\Llm\LlmRequest;
use MohamedFayez\AiAssistant\Llm\Message;
use PHPUnit\Framework\TestCase;

final class TokenCounterTest extends TestCase
{
    private const USAGE = ['input_tokens' => 1000, 'output_tokens' => 200, 'cache_creation_input_tokens' => 400, 'cache_read_input_tokens' => 5000, 'server_tool_use' => ['x' => 9]];

    public function test_raw_counting_by_default_ignores_unknown_keys(): void
    {
        $counter = new TokenCounter(new GuardrailConfig);

        self::assertSame(6600, $counter->counted(self::USAGE));
        self::assertSame(['input' => 1000, 'output' => 200, 'cache_creation' => 400, 'cache_read' => 5000], $counter->tokens(self::USAGE));
        self::assertSame(0, $counter->counted([]));
    }

    public function test_weights_and_ceiling(): void
    {
        $c = new TokenCounter(new GuardrailConfig([], ['weights' => ['input' => 1, 'output' => 5, 'cache_creation' => 1.25, 'cache_read' => 0.1]]));

        self::assertSame(1000 + 1000 + 500 + 500, $c->counted(self::USAGE));
        // 0.1 * 1000 is 100.00000000000001 in floating point: it must not be charged as 101.
        self::assertSame(100, (new TokenCounter(new GuardrailConfig([], ['weights' => ['cache_read' => 0.1]])))->counted(['cache_read_input_tokens' => 1000]));
        self::assertSame(1, (new TokenCounter(new GuardrailConfig([], ['weights' => ['input' => 0.3]])))->counted(['input_tokens' => 1]));
    }

    public function test_invalid_weights_never_make_tokens_free(): void
    {
        $c = new TokenCounter(new GuardrailConfig([], ['weights' => ['input' => -3, 'output' => 'free']]));

        self::assertSame(1200, $c->counted(['input_tokens' => 1000, 'output_tokens' => 200]));
    }

    public function test_missing_usage_is_detected_and_junk_values_count_as_zero(): void
    {
        $c = new TokenCounter(new GuardrailConfig);

        self::assertFalse($c->hasUsage([]));
        self::assertFalse($c->hasUsage(['server_tool_use' => 1]));
        self::assertTrue($c->hasUsage(['output_tokens' => 0]));
        self::assertSame(['input' => 0, 'output' => 7, 'cache_creation' => 0, 'cache_read' => 0], $c->tokens(['input_tokens' => -5, 'output_tokens' => 7.9, 'cache_read_input_tokens' => 'x']));
    }

    public function test_cost_micros_come_from_raw_tokens_and_only_with_pricing(): void
    {
        self::assertSame(0, (new TokenCounter(new GuardrailConfig))->costMicros(self::USAGE));

        $c = new TokenCounter(new GuardrailConfig([], [
            'weights' => ['output' => 5],
            'pricing' => ['input' => 3, 'output' => 15, 'cache_creation' => 3.75, 'cache_read' => 0.3],
        ]));

        // Weights are ignored for cost: 1000*3 + 200*15 + 400*3.75 + 5000*0.3.
        self::assertSame(3000 + 3000 + 1500 + 1500, $c->costMicros(self::USAGE));
        self::assertSame(9000, $c->costMicros(self::USAGE), 'micro-units of the currency');
        self::assertSame(3, (new TokenCounter(new GuardrailConfig([], ['pricing' => ['input' => 3]])))->costMicros(['input_tokens' => 1]));
        self::assertSame(1, (new TokenCounter(new GuardrailConfig([], ['pricing' => ['input' => 0.4]])))->costMicros(['input_tokens' => 2]), 'rounded');
    }

    public function test_the_input_estimate_never_drops_below_the_previous_call(): void
    {
        $c = new TokenCounter(new GuardrailConfig);
        $request = new LlmRequest('system', [Message::user('hi')], [], 1024);

        $base = $c->estimateInput($request);
        self::assertGreaterThan(0, $base);
        self::assertSame($base, $c->estimateInput($request, []));
        self::assertSame(1700, $c->estimateInput($request, ['input_tokens' => 1000, 'output_tokens' => 200, 'cache_read_input_tokens' => 500]));
        self::assertSame($base, $c->estimateInput($request, ['input_tokens' => 1]));
    }

    public function test_tool_result_bytes_are_estimated_denser_than_the_rest(): void
    {
        $c = new TokenCounter(new GuardrailConfig);
        $payload = str_repeat('{"a":1,"b":[2,3]}', 300);
        $asText = new LlmRequest('', [Message::user($payload)], [], 1);
        $asResult = new LlmRequest('', [Message::toolResults([Message::toolResultBlock('t1', $payload, false)])], [], 1);

        // Same payload: 3 bytes per token as user text, 2 as a tool result.
        self::assertGreaterThan((int) ($c->estimateInput($asText) * 1.3), $c->estimateInput($asResult));
        self::assertGreaterThanOrEqual((int) floor(strlen($payload) / 2), $c->estimateInput($asResult));
    }

    public function test_arabic_text_estimates_higher_per_character_than_ascii(): void
    {
        $c = new TokenCounter(new GuardrailConfig);
        $ascii = new LlmRequest('', [Message::user(str_repeat('a', 3000))], [], 1);
        $arabic = new LlmRequest('', [Message::user(str_repeat('ع', 3000))], [], 1);

        self::assertGreaterThan($c->estimateInput($ascii), $c->estimateInput($arabic));
    }
}
