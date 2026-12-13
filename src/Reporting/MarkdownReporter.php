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
        $lines[] = isset($result->meta['dynamic'])
            ? '> Deterministic static analysis, plus runtime traces recorded by the host\'s own tests (marked `[runtime]`; they never make an operation eligible). This tool executed and modified nothing. No LLM was used.'
            : '> Deterministic static analysis. No code was executed or modified. No LLM was used.';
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

        return array_merge([
            '- **Generated:** '.($meta['generated_at'] ?? 'n/a').' · **Package:** '.($meta['package_version'] ?? 'unknown').' · **Schema:** '.($meta['schema_version'] ?? 'unknown'),
            '- **Base path:** `'.($meta['base_path'] ?? 'n/a').'`',
            '- **Routes seen:** '.($meta['total_routes'] ?? 0).' · **Operations:** '.($meta['analyzed_operations'] ?? 0),
        ], $this->dynamicMeta($meta), ['']);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return list<string>
     */
    private function dynamicMeta(array $meta): array
    {
        $d = $meta['dynamic'] ?? null;
        if (! is_array($d)) {
            return [];
        }

        $lines = ['- **Runtime traces:** '.(int) ($d['accepted_files'] ?? 0).' of '.(int) ($d['files'] ?? 0).' file(s) accepted · '.(int) ($d['observations'] ?? 0).' observation(s): '
            .(int) ($d['matched'] ?? 0).' matched, '.(int) ($d['stale'] ?? 0).' stale, '.(int) ($d['unmatched'] ?? 0).' unmatched · sha256 `'.$this->code((string) ($d['traces_sha256'] ?? '')).'`'];

        if (($d['route_source_middleware_checked'] ?? true) === false) {
            $lines[] = '- **Runtime staleness:** the middleware list was not compared (static route source).';
        }
        foreach ((array) ($d['rejected_files'] ?? []) as $rejected) {
            $lines[] = '    - rejected `'.$this->code((string) ($rejected['file'] ?? '')).'`: '.$this->text((string) ($rejected['reason'] ?? ''));
        }

        return $lines;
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
            $lines[] = '- ['.EvidenceStrength::label($e->strength).']'.($e->isDynamic() ? ' `[runtime]`' : '').' _'.EvidenceCategory::label($e->category).'_: '.($e->isDynamic() ? $this->text($e->statement) : $e->statement);
            foreach ($e->citations as $c) {
                /** @var Citation $c */
                $lines[] = '    - ↳ '.$c->label();
            }
        }
        $lines[] = '';

        $lines = array_merge($lines, $this->runtime($op));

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
     * The per-operation runtime section (only when traces were ingested).
     *
     * @return list<string>
     */
    private function runtime(BusinessOperation $op): array
    {
        $d = $op->dynamic;
        if ($d === null) {
            return [];
        }

        $statuses = [];
        foreach ((array) ($d['statuses'] ?? []) as $code => $n) {
            $statuses[] = $this->code((string) $code).'×'.(int) $n;
        }
        $gates = [];
        foreach ((array) ($d['gates'] ?? []) as $g) {
            $gates[] = '`'.$this->code((string) ($g['policy'] ?? '')).'::'.$this->code((string) ($g['ability'] ?? '')).'` (allowed '.(int) ($g['allowed'] ?? 0).', denied '.(int) ($g['denied'] ?? 0).')';
        }
        $tests = array_map(fn ($t): string => '`'.$this->code((string) $t).'`', array_slice((array) ($d['tests'] ?? []), 0, 5));
        $more = count((array) ($d['tests'] ?? [])) - count($tests);

        $lines = ['**Runtime `[runtime]` (traces from the host\'s tests):** '.$this->text((string) ($d['status'] ?? 'not_observed'))
            .' — '.(int) ($d['observations'] ?? 0).' current observation(s), '.(int) ($d['stale_observations'] ?? 0).' stale, '.(int) ($d['clean_observations'] ?? 0).' clean'];

        if ((int) ($d['observations'] ?? 0) > 0) {
            $lines[] = '- Tests: '.implode(', ', $tests).($more > 0 ? ' (+'.$more.' more)' : '');
            $lines[] = '- Statuses: '.implode(', ', $statuses).' · actors: '.(int) ($d['actors']['authenticated'] ?? 0).' authenticated, '.(int) ($d['actors']['guest'] ?? 0).' guest';
            if ($gates !== []) {
                $lines[] = '- Authorization checks: '.implode(', ', $gates);
            }
            $lines[] = '- Corroborated by: '.($this->list((array) ($d['corroborated_by'] ?? [])) ?: '-').' · contradicted by: '.($this->list((array) ($d['contradicted_by'] ?? [])) ?: '-');
        }
        if (($d['flags'] ?? []) !== []) {
            $lines[] = '- Flags: '.$this->list((array) $d['flags']).' — a forced read is refused';
        }
        $lines[] = '';

        return $lines;
    }

    /**
     * @param  list<mixed>  $items
     */
    private function list(array $items): string
    {
        return implode(', ', array_map(fn ($i): string => $this->text((string) $i), $items));
    }

    /** Inside a code span: no backticks, no line breaks. */
    private function code(string $text): string
    {
        return str_replace('`', "'", preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '');
    }

    /** Plain Markdown text built from trace-derived strings: control characters out, specials escaped. */
    private function text(string $text): string
    {
        return addcslashes(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '', '\\`*_[]<>|#~');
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
