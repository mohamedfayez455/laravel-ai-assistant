<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Guardrails;

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Support\Carbon;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\StoreFailure;
use MohamedFayez\AiAssistant\Guardrails\GuardrailConfig;
use MohamedFayez\AiAssistant\Guardrails\GuardrailStore;
use MohamedFayez\AiAssistant\Guardrails\RateGuard;
use MohamedFayez\AiAssistant\Tests\Support\FakeCacheFactory;
use PHPUnit\Framework\TestCase;

final class RateGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-05-10 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $guardrails
     */
    private function guard(array $guardrails): RateGuard
    {
        $config = new GuardrailConfig($guardrails);

        return new RateGuard(new GuardrailStore(new FakeCacheFactory(new ArrayStore), $config, true), $config);
    }

    private function ctx(int $id): GuardAuthContext
    {
        return GuardAuthContext::for(new GenericUser(['id' => $id]));
    }

    public function test_chats_are_limited_per_user_per_minute_with_the_retry_after(): void
    {
        $g = $this->guard(['chats_per_minute' => 2]);

        self::assertNull($g->hitChat($this->ctx(1)));
        self::assertNull($g->hitChat($this->ctx(1)));
        $retry = $g->hitChat($this->ctx(1));
        self::assertGreaterThanOrEqual(1, $retry);
        self::assertLessThanOrEqual(60, $retry);
        self::assertNull($g->hitChat($this->ctx(2)), 'another user');

        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        self::assertNull($g->hitChat($this->ctx(1)), 'the window passed');
    }

    public function test_chat_and_tool_counters_are_independent_and_zero_is_off(): void
    {
        $g = $this->guard(['chats_per_minute' => 1, 'tool_calls_per_minute' => 1]);

        self::assertNull($g->hitChat($this->ctx(1)));
        self::assertNull($g->hitTool($this->ctx(1)));
        self::assertNotNull($g->hitChat($this->ctx(1)));
        self::assertNotNull($g->hitTool($this->ctx(1)));

        $off = $this->guard(['chats_per_minute' => 0, 'tool_calls_per_minute' => 0]);
        for ($i = 0; $i < 100; $i++) {
            self::assertNull($off->hitChat($this->ctx(1)));
            self::assertNull($off->hitTool($this->ctx(1)));
        }
    }

    public function test_a_broken_store_is_a_store_failure(): void
    {
        $config = new GuardrailConfig(['chats_per_minute' => 1]);
        $factory = new class implements Factory
        {
            public function store($name = null)
            {
                throw new \RuntimeException('down');
            }
        };

        $this->expectException(StoreFailure::class);
        (new RateGuard(new GuardrailStore($factory, $config, true), $config))->hitChat($this->ctx(1));
    }
}
