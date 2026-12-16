<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

use Illuminate\Support\Carbon;

/**
 * The budget day: the calendar date in `budgets.timezone`, resetting at local midnight. Reads Carbon's "now", so it
 * honours Carbon::setTestNow(). Holds the zone name only.
 */
final class DayClock
{
    public function __construct(private string $timezone = 'UTC') {}

    public function timezone(): string
    {
        return $this->timezone;
    }

    public function now(): Carbon
    {
        return Carbon::now($this->timezone);
    }

    /**
     * Y-m-d in the budget zone.
     */
    public function today(): string
    {
        return $this->now()->format('Y-m-d');
    }

    /**
     * The next local midnight (DST-correct: calendar arithmetic, not 86400 seconds).
     */
    public function resetsAt(): Carbon
    {
        return $this->now()->startOfDay()->addDay()->startOfDay();
    }

    public function secondsUntilReset(): int
    {
        return max(1, $this->resetsAt()->getTimestamp() - $this->now()->getTimestamp());
    }

    /**
     * Cache TTL of a counter: until the next midnight plus an hour (cleanup only; the date is in the key).
     */
    public function ttl(): int
    {
        return $this->secondsUntilReset() + 3600;
    }
}
