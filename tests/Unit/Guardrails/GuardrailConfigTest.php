<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Guardrails;

use MohamedFayez\AiAssistant\Guardrails\GuardrailConfig;
use PHPUnit\Framework\TestCase;

final class GuardrailConfigTest extends TestCase
{
    public function test_the_defaults_are_the_adr_defaults(): void
    {
        $c = new GuardrailConfig;

        self::assertNull($c->storeName());
        self::assertSame('ai-assistant:guardrails:', $c->prefix());
        self::assertFalse($c->failOpen());
        self::assertSame(2, $c->maxIdenticalToolCalls());
        self::assertSame(3, $c->maxConsecutiveToolErrors());
        self::assertSame(0, $c->chatsPerMinute());
        self::assertSame(60, $c->toolCallsPerMinute());
        self::assertSame(200000, $c->perUserDaily());
        self::assertSame(0, $c->perTenantDaily());
        self::assertSame(0, $c->globalDaily());
        self::assertSame('UTC', $c->timezone());
        self::assertSame(['input' => 1.0, 'output' => 1.0, 'cache_creation' => 1.0, 'cache_read' => 1.0], $c->weights());
        self::assertFalse($c->hasPricing());
        self::assertTrue($c->storeBacked());
        self::assertSame([], $c->warnings());
    }

    public function test_an_invalid_value_falls_back_to_that_keys_default_never_to_off(): void
    {
        foreach ([-1, 'abc', 1.5, true, [], '12x', -0.5] as $bad) {
            $c = new GuardrailConfig(['tool_calls_per_minute' => $bad, 'max_identical_tool_calls' => $bad], ['per_user_daily' => $bad]);

            self::assertSame(200000, $c->perUserDaily(), var_export($bad, true));
            self::assertSame(60, $c->toolCallsPerMinute());
            self::assertSame(2, $c->maxIdenticalToolCalls());
            self::assertCount(3, $c->warnings());
        }
    }

    public function test_raw_env_strings_are_parsed_not_cast(): void
    {
        // raw value => [expected per_user_daily, expected tool_calls_per_minute, warnings per key]
        $cases = [
            'empty' => ['', 200000, 60, 0],
            'blank' => ['   ', 200000, 60, 0],
            'abc' => ['abc', 200000, 60, 1],
            '200k' => ['200k', 200000, 60, 1],
            'explicit zero' => ['0', 0, 0, 0],
            'negative' => ['-5', 200000, 60, 1],
            'padded' => [' 1000 ', 1000, 1000, 0],
            'null' => [null, 200000, 60, 0],
        ];

        foreach ($cases as $label => [$raw, $user, $tools, $warnings]) {
            $c = new GuardrailConfig(['tool_calls_per_minute' => $raw], ['per_user_daily' => $raw]);

            // Only an explicit zero turns a limit off: "abc" must never mean unlimited, "200k" never 200.
            self::assertSame($user, $c->perUserDaily(), $label);
            self::assertSame($tools, $c->toolCallsPerMinute(), $label);
            self::assertCount($warnings * 2, $c->warnings(), $label);
        }
    }

    public function test_the_master_switch_defaults_on_and_only_an_explicit_off_disables(): void
    {
        self::assertTrue((new GuardrailConfig)->enabled());
        self::assertTrue((new GuardrailConfig(['enabled' => '']))->enabled());

        foreach ([false, 'false', '0', 0, 'off'] as $off) {
            $c = new GuardrailConfig(['enabled' => $off]);
            self::assertFalse($c->enabled(), var_export($off, true));
            self::assertFalse($c->storeBacked(), 'a disabled plane never touches the store');
        }

        $junk = new GuardrailConfig(['enabled' => 'maybe']);
        self::assertTrue($junk->enabled());
        self::assertCount(1, $junk->warnings());
    }

    public function test_only_an_explicit_zero_switches_a_limit_off_and_numeric_strings_are_read(): void
    {
        $c = new GuardrailConfig(['tool_calls_per_minute' => 0, 'chats_per_minute' => '5'], ['per_user_daily' => 0, 'global_daily' => '1000', 'per_tenant_daily' => 7.0]);

        self::assertSame(0, $c->perUserDaily());
        self::assertSame(0, $c->toolCallsPerMinute());
        self::assertSame(5, $c->chatsPerMinute());
        self::assertSame(1000, $c->globalDaily());
        self::assertSame(7, $c->perTenantDaily());
        self::assertSame([], $c->warnings());
        self::assertTrue($c->storeBacked());

        $off = new GuardrailConfig(['tool_calls_per_minute' => 0], ['per_user_daily' => 0]);
        self::assertFalse($off->storeBacked(), 'nothing store-backed is on');
    }

    public function test_the_failure_mode_timezone_and_weights_fall_back_safely(): void
    {
        $c = new GuardrailConfig(['on_store_failure' => 'maybe'], ['timezone' => 'Mars/Base', 'weights' => ['input' => -1, 'output' => 'x', 'cache_read' => 0.1, 'cache_creation' => 1.25]]);

        self::assertFalse($c->failOpen());
        self::assertSame('UTC', $c->timezone());
        self::assertSame(['input' => 1.0, 'output' => 1.0, 'cache_creation' => 1.25, 'cache_read' => 0.1], $c->weights());
        self::assertCount(4, $c->warnings());

        self::assertTrue((new GuardrailConfig(['on_store_failure' => 'open'], ['timezone' => 'Asia/Riyadh', 'weights' => ['output' => 0]]))->failOpen());
        self::assertSame('Asia/Riyadh', (new GuardrailConfig([], ['timezone' => 'Asia/Riyadh']))->timezone());
        self::assertSame(0.0, (new GuardrailConfig([], ['weights' => ['output' => 0]]))->weights()['output']);
    }

    public function test_pricing_is_optional_and_invalid_prices_are_ignored(): void
    {
        $c = new GuardrailConfig([], ['pricing' => ['currency' => 'SAR', 'input' => 3, 'output' => 'free', 'cache_read' => null]]);

        self::assertTrue($c->hasPricing());
        self::assertSame('SAR', $c->currency());
        self::assertSame(['input' => 3.0, 'output' => null, 'cache_creation' => null, 'cache_read' => null], $c->prices());
        self::assertCount(1, $c->warnings());
    }
}
