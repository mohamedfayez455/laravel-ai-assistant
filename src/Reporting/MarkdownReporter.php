<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Reporting;

use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use MohamedFayez\AiAssistant\Domain\Parameter;

/**
 * Renders a discovery result as a human-readable Markdown report. Operations are
 * ordered exceptions-first (conflicts and low completeness at the top).
 */
final class MarkdownReporter
{
    public function render(DiscoveryResult $result): string
    {
        $lines = [];
        $lines[] = '# AI Assistant — Business Operation Discovery Report';
        $lines[] = '';
        $lines[] = '> Deterministic static analysis. No code was executed or modified. No LLM was used.';
        $lines[] = '';
        $lines = array_merge($lines, $this->meta($result));
        $lines = array_merge($lines, $this->statsTable($result));
        $lines[] = '';
        $lines[] = '## Operations (exceptions first)';
        $lines[] = '';

        foreach ($result->operations as $op) {
            $lines = array_merge($lines, $this->operation($op));
        }

        $lines = array_merge($lines, $this->skipped($result));

        return implode("\n", $lines)."\n";
    }

    /**
     * @return list<string>
     */
    private function meta(DiscoveryResult $result): array
    {
        $meta = $result->meta;

        return [
            '- **Generated:** '.($meta['generated_at'] ?? 'n/a').' · **Package:** '.($meta['package_version'] ?? 'unknown').' · **Schema:** '.($meta['schema_version'] ?? 'unknown'),
            '- **Base path:** `'.($meta['base_path'] ?? 'n/a').'`',
            '- **Routes seen:** '.($meta['total_routes'] ?? 0).' · **Operations:** '.($meta['analyzed_operations'] ?? 0),
            '',
        ];
    }

    /**
     * @return list<string>
     */
    private function statsTable(DiscoveryResult $result): array
    {
        $s = $result->stats();
        $byKind = [];
        foreach ($s['by_kind'] as $kind => $n) {
            $byKind[] = $kind.': '.$n;
        }

        return [
            '## Summary',
            '',
            '| Metric | Value |',
            '| --- | --- |',
            '| Operations | '.$s['operations'].' |',
            '| By kind | '.(implode(', ', $byKind) ?: 'n/a').' |',
            '| With conflict | '.$s['with_conflict'].' |',
            '| Read-eligible | '.$s['read_eligible'].' |',
            '| Write-eligible (advisory) | '.$s['write_eligible'].' |',
            '| Needs review | '.$s['needs_review'].' |',
            '| Avg completeness | '.$s['avg_completeness'].' |',
            '| Skipped routes | '.$s['skipped_routes'].' |',
        ];
    }

    /**
     * @return list<string>
     */
    private function operation(BusinessOperation $op): array
    {
        $flags = [];
        if ($op->hasConflict()) {
            $flags[] = '⚠️ CONFLICT';
        }
        if ($op->eligibility->readOk) {
            $flags[] = '✅ read-eligible';
        }

        $lines = [];
        $lines[] = '### `'.$op->slug.'` — '.$op->title.($flags !== [] ? '  ('.implode(', ', $flags).')' : '');
        $lines[] = '';
        $lines[] = '- **Kind:** '.OperationKind::label($op->kind);
        $lines[] = '- **Completeness:** '.$op->completeness->score().' ('.$op->completeness->filledCount().'/6'
            .($op->completeness->missing() !== [] ? '; missing: '.implode(', ', $op->completeness->missing()) : '').')';
        $lines[] = '- **Read eligible:** '.($op->eligibility->readOk ? 'yes' : 'no').' — '.implode(' ', $op->eligibility->readReasons);
        $lines[] = '- **Write eligible:** '.($op->eligibility->writeOk ? 'yes' : 'no').' — '.implode(' ', $op->eligibility->writeReasons);
        $lines[] = '';

        $lines[] = '**Entry points:**';
        foreach ($op->entryPoints as $entry) {
            $lines[] = '- `'.$entry->signature().'`'.($entry->middleware !== [] ? ' — middleware: '.implode(', ', $entry->middleware) : '');
        }
        $lines[] = '';

        if ($op->parameters !== []) {
            $lines[] = '**Parameters:**';
            $lines[] = '';
            $lines[] = '| Name | Type | Required | Source | Identity |';
            $lines[] = '| --- | --- | --- | --- | --- |';
            foreach ($op->parameters as $p) {
                /** @var Parameter $p */
                $lines[] = '| '.$p->name.' | '.($p->type ?? '—').' | '.($p->required ? 'yes' : 'no').' | '.$p->source.' | '.($p->isIdentity ? '⚠️ yes' : 'no').' |';
            }
            $lines[] = '';
        }

        $lines[] = '**Evidence:**';
        foreach ($op->evidence as $e) {
            /** @var Evidence $e */
            $lines[] = '- ['.EvidenceStrength::label($e->strength).'] _'.EvidenceCategory::label($e->category).'_: '.$e->statement;
            foreach ($e->citations as $c) {
                /** @var Citation $c */
                $lines[] = '    - ↳ '.$c->label();
            }
        }
        $lines[] = '';

        if ($op->groupingNotes !== []) {
            $lines[] = '**Grouping notes:**';
            foreach ($op->groupingNotes as $note) {
                $lines[] = '- '.$note;
            }
            $lines[] = '';
        }

        $lines[] = '---';
        $lines[] = '';

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function skipped(DiscoveryResult $result): array
    {
        if ($result->skippedRoutes === []) {
            return [];
        }

        $lines = ['## Skipped routes (not analyzable)', ''];
        $lines[] = '| Route | Reason |';
        $lines[] = '| --- | --- |';
        foreach ($result->skippedRoutes as $skip) {
            $lines[] = '| `'.$skip['route'].'` | '.$skip['reason'].' |';
        }
        $lines[] = '';

        return $lines;
    }
}
