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
                $op->kind,
                (string) $op->completeness->score(),
                $op->eligibility->readOk ? 'yes' : 'no',
                $op->hasConflict() ? 'yes' : '-',
            ];
        }

        return $rows;
    }

    /**
     * One line about the runtime traces, or null when none were ingested.
     */
    public function dynamicLine(DiscoveryResult $result): ?string
    {
        $d = $result->meta['dynamic'] ?? null;
        if (! is_array($d)) {
            return null;
        }

        $s = $result->stats();
        $files = (int) ($d['files'] ?? 0);
        $rejected = $files !== (int) ($d['accepted_files'] ?? 0) ? ' ('.($files - (int) ($d['accepted_files'] ?? 0)).' rejected)' : '';

        return 'Dynamic corroboration: '.$files.' files'.$rejected.', '.(int) ($d['observations'] ?? 0).' observations — '
            .(int) ($d['matched'] ?? 0).' matched, '.(int) ($d['stale'] ?? 0).' stale, '.(int) ($d['unmatched'] ?? 0).' unmatched; '
            .(int) ($s['dynamic_corroborated'] ?? 0).' corroborated, '.(int) ($s['dynamic_contradicted'] ?? 0).' contradicted.';
    }

    /**
     * Per-operation lines for what runtime observation contradicted or flagged. The statements are
     * built from validated trace fields; control characters are removed anyway.
     *
     * @return list<string>
     */
    public function runtimeFindings(DiscoveryResult $result): array
    {
        $lines = [];

        foreach ($result->operations as $op) {
            foreach ($op->evidence as $e) {
                if ($e->isDynamic() && $e->isConflict()) {
                    $lines[] = '[runtime] '.$this->plain($op->slug).': '.$this->plain($e->statement);
                }
            }

            foreach ((array) ($op->dynamic['flags'] ?? []) as $flag) {
                $lines[] = '[runtime] '.$this->plain($op->slug).': flag '.$this->plain((string) $flag).' — a forced read is refused.';
            }
        }

        return $lines;
    }

    private function plain(string $text): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $text);
    }
}
