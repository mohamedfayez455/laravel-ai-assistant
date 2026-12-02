<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

use MohamedFayez\AiAssistant\Domain\BusinessOperation;

/**
 * The output of one discovery run: the candidate operations, the routes that
 * were skipped (with reasons), and summary statistics.
 */
final class DiscoveryResult
{
    /**
     * @param  list<BusinessOperation>  $operations
     * @param  list<array{route: string, reason: string}>  $skippedRoutes
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly array $operations,
        public readonly array $skippedRoutes,
        public readonly array $meta = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function stats(): array
    {
        $byKind = [];
        $withConflict = 0;
        $readOk = 0;
        $writeOk = 0;
        $scoreSum = 0.0;

        foreach ($this->operations as $op) {
            $byKind[$op->kind->value] = ($byKind[$op->kind->value] ?? 0) + 1;
            $withConflict += $op->hasConflict() ? 1 : 0;
            $readOk += $op->eligibility->readOk ? 1 : 0;
            $writeOk += $op->eligibility->writeOk ? 1 : 0;
            $scoreSum += $op->completeness->score();
        }

        $count = count($this->operations);

        return [
            'operations' => $count,
            'skipped_routes' => count($this->skippedRoutes),
            'by_kind' => $byKind,
            'with_conflict' => $withConflict,
            'read_eligible' => $readOk,
            'write_eligible' => $writeOk,
            'needs_review' => $count - $readOk,
            'avg_completeness' => $count > 0 ? round($scoreSum / $count, 2) : 0.0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'meta' => $this->meta,
            'stats' => $this->stats(),
            'operations' => array_map(static fn (BusinessOperation $op): array => $op->toArray(), $this->operations),
            'skipped_routes' => $this->skippedRoutes,
        ];
    }
}
