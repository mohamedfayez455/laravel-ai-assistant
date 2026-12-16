<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Guardrails;

use Illuminate\Support\Carbon;
use MohamedFayez\AiAssistant\Guardrails\DayClock;
use PHPUnit\Framework\TestCase;

final class DayClockTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function freeze(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
    }

    public function test_utc_day_and_seconds_to_midnight(): void
    {
        $this->freeze('2026-05-10 23:59:00');
        $clock = new DayClock('UTC');

        self::assertSame('2026-05-10', $clock->today());
        self::assertSame(60, $clock->secondsUntilReset());
        self::assertSame(3660, $clock->ttl());
        self::assertSame('2026-05-11T00:00:00+00:00', $clock->resetsAt()->toIso8601String());

        $this->freeze('2026-05-11 00:00:01');
        self::assertSame('2026-05-11', $clock->today());
        self::assertSame(86399, $clock->secondsUntilReset());
    }

    public function test_riyadh_resets_at_21_00_utc(): void
    {
        $clock = new DayClock('Asia/Riyadh');

        $this->freeze('2026-05-10 20:59:00');
        self::assertSame('2026-05-10', $clock->today());
        self::assertSame(60, $clock->secondsUntilReset());

        $this->freeze('2026-05-10 21:00:01');
        self::assertSame('2026-05-11', $clock->today());
    }

    public function test_dst_days_are_23_and_25_hours_long(): void
    {
        $clock = new DayClock('Europe/Berlin');

        // 2026-03-29: clocks go forward at 02:00, the day has 23 hours. 00:30 CET = 23:30 UTC on the 28th; midnight is 22:00 UTC.
        $this->freeze('2026-03-28 23:30:00');
        self::assertSame('2026-03-29', $clock->today());
        self::assertSame(22 * 3600 + 1800, $clock->secondsUntilReset());

        // 2026-10-25: clocks go back, the day has 25 hours. 00:30 CEST = 22:30 UTC on the 24th; midnight is 23:00 UTC on the 25th.
        $this->freeze('2026-10-24 22:30:00');
        self::assertSame('2026-10-25', $clock->today());
        self::assertSame(24 * 3600 + 1800, $clock->secondsUntilReset());
    }
}
