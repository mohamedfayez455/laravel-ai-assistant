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
        public array $operations,
        public array $skippedRoutes,
        public array $meta = [],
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
        $observed = $corroborated = $contradicted = 0;

        foreach ($this->operations as $op) {
            $byKind[$op->kind] = ($byKind[$op->kind] ?? 0) + 1;
            $withConflict += $op->hasConflict() ? 1 : 0;
            $readOk += $op->eligibility->readOk ? 1 : 0;
            $writeOk += $op->eligibility->writeOk ? 1 : 0;
            $scoreSum += $op->completeness->score();

            $status = is_array($op->dynamic) ? ($op->dynamic['status'] ?? null) : null;
            $observed += in_array($status, [DynamicSummary::OBSERVED, DynamicSummary::CORROBORATED, DynamicSummary::CONTRADICTED], true) ? 1 : 0;
            $corroborated += $status === DynamicSummary::CORROBORATED ? 1 : 0;
            $contradicted += $status === DynamicSummary::CONTRADICTED ? 1 : 0;
        }

        $count = count($this->operations);

        $stats = [
            'operations' => $count,
            'skipped_routes' => count($this->skippedRoutes),
            'by_kind' => $byKind,
            'with_conflict' => $withConflict,
            'read_eligible' => $readOk,
            'write_eligible' => $writeOk,
            'needs_review' => $count - $readOk,
            'avg_completeness' => $count > 0 ? round($scoreSum / $count, 2) : 0.0,
        ];

        if (isset($this->meta['dynamic'])) {
            $stats['dynamic_observed'] = $observed;
            $stats['dynamic_corroborated'] = $corroborated;
            $stats['dynamic_contradicted'] = $contradicted;
        }

        return $stats;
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
