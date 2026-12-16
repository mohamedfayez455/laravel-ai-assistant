<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

/**
 * Today's usage of one budget scope (ADR 0014 section 9). Host-side data: showing tenant or global numbers to end
 * users is the host's choice.
 */
final class ScopeUsage
{
    /**
     * @param  string  $scope  user|tenant|global
     * @param  int  $limit  tokens per day, 0 = unlimited
     * @param  ?int  $remaining  null when unlimited
     * @param  string  $resetsAt  ISO-8601
     * @param  ?float  $estimatedCost  in currency units; null without pricing
     */
    public function __construct(
        public string $scope,
        public string $day,
        public string $timezone,
        public int $used,
        public int $limit,
        public ?int $remaining,
        public bool $exhausted,
        public string $resetsAt,
        public ?float $estimatedCost,
        public ?string $currency,
    ) {}

    /**
     * @return array{scope: string, day: string, timezone: string, used: int, limit: int, remaining: ?int, exhausted: bool, resets_at: string, estimated_cost: ?float, currency: ?string}
     */
    public function toArray(): array
    {
        return [
            'scope' => $this->scope,
            'day' => $this->day,
            'timezone' => $this->timezone,
            'used' => $this->used,
            'limit' => $this->limit,
            'remaining' => $this->remaining,
            'exhausted' => $this->exhausted,
            'resets_at' => $this->resetsAt,
            'estimated_cost' => $this->estimatedCost,
            'currency' => $this->currency,
        ];
    }
}
