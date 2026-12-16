<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use MohamedFayez\AiAssistant\Tests\TestCase;

final class ConfigTest extends TestCase
{
    public function test_gateway_config_keys_are_merged_with_their_defaults(): void
    {
        $config = config('ai-assistant');

        self::assertTrue($config['tools']['auto_enable_reads']);
        self::assertSame([], $config['tools']['include']);
        self::assertSame([], $config['tools']['exclude']);
        self::assertSame([], $config['tools']['descriptions']);
        self::assertFalse($config['tools']['allow_forced_reads'], 'forced reads must be opt-in');
        self::assertSame(100, $config['review']['history_keep']);
        self::assertStringEndsWith('ai-assistant/tools/manifest.json', $config['tools']['manifest_path']);

        self::assertTrue($config['execution']['enabled']);
        self::assertSame(['Authorization', 'Accept-Language'], $config['execution']['forward_headers']);
        self::assertSame(32768, $config['execution']['max_response_bytes']);
        self::assertArrayHasKey('remote_addr', $config['execution']);
        self::assertNull($config['execution']['remote_addr']);
        self::assertContains('password', $config['execution']['redact_keys']);
        self::assertContains('two_factor_recovery_codes', $config['execution']['redact_keys']);

        self::assertSame('anthropic', $config['llm']['provider']);
        self::assertSame('https://api.anthropic.com', $config['llm']['anthropic']['base_url']);
        self::assertSame('2023-06-01', $config['llm']['anthropic']['version']);
        self::assertSame(1024, $config['llm']['anthropic']['max_tokens']);
        self::assertSame(60, $config['llm']['anthropic']['timeout']);

        self::assertSame(['max_iterations' => 5, 'max_tool_calls' => 10, 'max_duration_seconds' => 60, 'system_prompt' => null], $config['chat']);
        self::assertSame(['enabled' => false, 'prefix' => 'ai-assistant', 'middleware' => ['web', 'auth', 'throttle:20,1'], 'max_messages' => 30, 'max_chars' => 8000, 'max_total_chars' => 32000], $config['http']);
        self::assertSame(['enabled' => true, 'channel' => null], $config['audit']);

        // Guardrails (ADR 0014): additive keys with the documented defaults.
        self::assertSame(['enabled' => true, 'store' => null, 'prefix' => 'ai-assistant:guardrails:', 'on_store_failure' => 'closed', 'max_identical_tool_calls' => 2, 'max_consecutive_tool_errors' => 3, 'chats_per_minute' => 0, 'tool_calls_per_minute' => 60], $config['guardrails']);
        self::assertSame([200000, 0, 0, 'UTC'], [$config['budgets']['per_user_daily'], $config['budgets']['per_tenant_daily'], $config['budgets']['global_daily'], $config['budgets']['timezone']]);
        self::assertSame(['max_tools' => 40, 'context_messages' => 3, 'always' => [], 'keywords' => [], 'intent_terms' => []], $config['tools']['ranking']);

        // Existing keys are untouched.
        self::assertTrue($config['storage']['cache_enabled']);
        self::assertSame('runtime', $config['discovery']['route_source']);
    }
}
