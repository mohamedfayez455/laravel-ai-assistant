<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Reporting;

use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;

/**
 * Builds a compact CLI summary (headline + table rows) for the console command.
 */
final class CliSummaryRenderer
{
    /**
     * @return list<string>
     */
    public function headline(DiscoveryResult $result): array
    {
        $s = $result->stats();
        $byKind = [];
        foreach ($s['by_kind'] as $kind => $n) {
            $byKind[] = "{$kind}={$n}";
        }

        return [
            "Operations: {$s['operations']}  (".implode(' ', $byKind).')',
            "Conflicts: {$s['with_conflict']}   Read-eligible: {$s['read_eligible']}   Needs review: {$s['needs_review']}",
            "Avg completeness: {$s['avg_completeness']}   Skipped routes: {$s['skipped_routes']}",
        ];
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public function rows(DiscoveryResult $result): array
    {
        $rows = [];

        foreach ($result->operations as $op) {
            $rows[] = [
                $op->slug,
                $op->kind->value,
                (string) $op->completeness->score(),
                $op->eligibility->readOk ? 'yes' : 'no',
                $op->hasConflict() ? 'yes' : '-',
            ];
        }

        return $rows;
    }
}
