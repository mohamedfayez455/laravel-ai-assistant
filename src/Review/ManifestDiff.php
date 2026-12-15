<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * Structural per-slug difference of two manifests: tools added, removed,
 * renamed, description, schema, binding and forced changes, plus skipped changes.
 */
final class ManifestDiff
{
    /**
     * @param  list<array{slug: string, name: string}>  $added
     * @param  list<array{slug: string, name: string}>  $removed
     * @param  list<array{slug: string, changes: list<string>}>  $changed
     * @param  array{added: list<array{slug: string, reason: string}>, removed: list<array{slug: string, reason: string}>, changed: list<array{slug: string, from: string, to: string}>}  $skipped
     */
    private function __construct(private array $added, private array $removed, private array $changed, private array $skipped) {}

    /**
     * @param  ?ToolManifest  $from  null = nothing published yet
     */
    public static function between(?ToolManifest $from, ToolManifest $to): self
    {
        $old = $new = [];
        foreach ($from !== null ? $from->tools : [] as $t) {
            $old[$t->slug] = $t;
        }
        foreach ($to->tools as $t) {
            $new[$t->slug] = $t;
        }

        $added = $removed = $changed = [];

        foreach ($new as $slug => $tool) {
            if (! isset($old[$slug])) {
                $added[] = ['slug' => $slug, 'name' => $tool->name];
            } elseif (($changes = self::toolChanges($old[$slug], $tool)) !== []) {
                $changed[] = ['slug' => $slug, 'changes' => $changes];
            }
        }

        foreach ($old as $slug => $tool) {
            if (! isset($new[$slug])) {
                $removed[] = ['slug' => $slug, 'name' => $tool->name];
            }
        }

        $oldSkipped = $newSkipped = [];
        foreach ($from !== null ? $from->skipped : [] as $s) {
            $oldSkipped[$s['slug']] = $s['reason'];
        }
        foreach ($to->skipped as $s) {
            $newSkipped[$s['slug']] = $s['reason'];
        }

        $skipped = ['added' => [], 'removed' => [], 'changed' => []];
        foreach ($newSkipped as $slug => $reason) {
            if (! isset($oldSkipped[$slug])) {
                $skipped['added'][] = ['slug' => $slug, 'reason' => $reason];
            } elseif ($oldSkipped[$slug] !== $reason) {
                $skipped['changed'][] = ['slug' => $slug, 'from' => $oldSkipped[$slug], 'to' => $reason];
            }
        }
        foreach ($oldSkipped as $slug => $reason) {
            if (! isset($newSkipped[$slug])) {
                $skipped['removed'][] = ['slug' => $slug, 'reason' => $reason];
            }
        }

        return new self($added, $removed, $changed, $skipped);
    }

    public function isEmpty(): bool
    {
        return $this->added === [] && $this->removed === [] && $this->changed === []
            && $this->skipped['added'] === [] && $this->skipped['removed'] === [] && $this->skipped['changed'] === [];
    }

    /**
     * @return list<string> slugs of tools that are new, gone or changed
     */
    public function slugs(string $what): array
    {
        return array_column($what === 'changed' ? $this->changed : ($what === 'added' ? $this->added : $this->removed), 'slug');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['added' => $this->added, 'removed' => $this->removed, 'changed' => $this->changed, 'skipped' => $this->skipped];
    }

    /**
     * @return list<string>
     */
    public function toLines(): array
    {
        $lines = [];

        foreach ($this->added as $t) {
            $lines[] = '+ '.$t['slug'].' ('.$t['name'].')';
        }
        foreach ($this->removed as $t) {
            $lines[] = '- '.$t['slug'].' ('.$t['name'].')';
        }
        foreach ($this->changed as $c) {
            $lines[] = '~ '.$c['slug'];
            foreach ($c['changes'] as $change) {
                $lines[] = '    '.$change;
            }
        }

        if ($this->skipped['added'] !== [] || $this->skipped['removed'] !== [] || $this->skipped['changed'] !== []) {
            $lines[] = 'skipped:';
            foreach ($this->skipped['added'] as $s) {
                $lines[] = '  + '.$s['slug'].' ('.$s['reason'].')';
            }
            foreach ($this->skipped['removed'] as $s) {
                $lines[] = '  - '.$s['slug'].' ('.$s['reason'].')';
            }
            foreach ($this->skipped['changed'] as $s) {
                $lines[] = '  ~ '.$s['slug'].': '.$s['from'].' → '.$s['to'];
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private static function toolChanges(ToolDefinition $a, ToolDefinition $b): array
    {
        $out = [];

        if ($a->name !== $b->name) {
            $out[] = 'renamed: '.$a->name.' → '.$b->name;
        }

        if ($a->description !== $b->description) {
            $out[] = 'description changed';
        }

        foreach (self::schemaChanges($a->inputSchema, $b->inputSchema) as $change) {
            $out[] = 'schema: '.$change;
        }

        foreach (array_unique(array_merge(array_keys($a->binding), array_keys($b->binding))) as $key) {
            $x = $a->binding[$key] ?? null;
            $y = $b->binding[$key] ?? null;

            if (Canonical::json($x) !== Canonical::json($y)) {
                $out[] = 'binding: '.$key.' changed: '.self::show($x).' → '.self::show($y);
            }
        }

        if ($a->isForced() !== $b->isForced()) {
            $out[] = 'forced: '.self::show($a->isForced()).' → '.self::show($b->isForced());
        } elseif ($b->isForced() && ($a->review['force_reason'] ?? null) !== ($b->review['force_reason'] ?? null)) {
            $out[] = 'forced: reason changed';
        }

        if (Canonical::json($a->review['write_signoff'] ?? null) !== Canonical::json($b->review['write_signoff'] ?? null)) {
            $out[] = 'write sign-off changed';
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return list<string>
     */
    private static function schemaChanges(array $a, array $b): array
    {
        $out = [];

        if (($a['type'] ?? null) !== ($b['type'] ?? null)) {
            $out[] = 'type '.self::show($a['type'] ?? null).' → '.self::show($b['type'] ?? null);
        }

        $ra = (array) ($a['required'] ?? []);
        $rb = (array) ($b['required'] ?? []);
        if (array_diff($rb, $ra) !== []) {
            $out[] = 'required added: '.implode(', ', array_diff($rb, $ra));
        }
        if (array_diff($ra, $rb) !== []) {
            $out[] = 'required removed: '.implode(', ', array_diff($ra, $rb));
        }

        $pa = (array) ($a['properties'] ?? []);
        $pb = (array) ($b['properties'] ?? []);
        foreach (array_diff_key($pb, $pa) as $name => $_) {
            $out[] = 'property added: '.$name;
        }
        foreach (array_diff_key($pa, $pb) as $name => $_) {
            $out[] = 'property removed: '.$name;
        }

        foreach (array_intersect_key($pa, $pb) as $name => $before) {
            $after = $pb[$name];
            foreach (array_unique(array_merge(array_keys((array) $before), array_keys((array) $after))) as $key) {
                $x = ((array) $before)[$key] ?? null;
                $y = ((array) $after)[$key] ?? null;

                if ($x === $y) {
                    continue;
                }

                $out[] = $key === 'description'
                    ? 'property '.$name.' description changed'
                    : 'property '.$name.' '.$key.': '.self::show($x).' → '.self::show($y);
            }
        }

        return $out;
    }

    /**
     * @param  mixed  $value
     */
    private static function show($value): string
    {
        if (is_array($value)) {
            return '['.implode(', ', array_map(static fn ($v): string => self::show($v), $value)).']';
        }

        return $value === null ? 'null' : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
    }
}
