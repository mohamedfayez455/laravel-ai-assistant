<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

/**
 * What one model call reserved, on which scopes and on which day (a commit goes to the day it was reserved on).
 */
final class Reservation
{
    /**
     * @param  list<UsageScope>  $scopes
     */
    public function __construct(
        public array $scopes,
        public int $amount,
        public string $day,
        public int $ttl,
    ) {}
}
