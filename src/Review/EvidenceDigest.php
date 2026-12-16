<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

/**
 * Digest of the evidence a forced read was reviewed against: kind, conflict,
 * read reasons and the authn / authz / ownership / read_write statements.
 * Dynamic (runtime-observed) evidence is skipped. Citations and line numbers are excluded, so line churn does not change it.
 */
final class EvidenceDigest
{
    private const CATEGORIES = ['authentication', 'authorization', 'ownership', 'read_write'];

    /**
     * @param  array<string, mixed>  $op  A discovery report operation.
     */
    public function of(array $op): string
    {
        $evidence = [];
        foreach (is_array($op['evidence'] ?? null) ? $op['evidence'] : [] as $e) {
            // Dynamic corroborations never change a digest (ADR 0011).
            if (is_array($e) && ($e['source'] ?? 'static') !== 'dynamic' && in_array($e['category'] ?? null, self::CATEGORIES, true)) {
                $evidence[] = [
                    'category' => (string) $e['category'],
                    'strength' => (string) ($e['strength'] ?? ''),
                    'statement' => (string) ($e['statement'] ?? ''),
                ];
            }
        }

        usort($evidence, static fn (array $a, array $b): int => strcmp(json_encode($a) ?: '', json_encode($b) ?: ''));

        $reasons = array_map('strval', array_filter((array) ($op['eligibility']['read_reasons'] ?? []), 'is_scalar'));
        sort($reasons);

        return 'sha256:'.hash('sha256', Canonical::json([
            'kind' => $op['kind'] ?? null,
            'has_conflict' => ($op['has_conflict'] ?? true) !== false,
            'read_reasons' => array_values($reasons),
            'evidence' => $evidence,
        ]));
    }

    /**
     * Digest a write sign-off is pinned to: kind, conflict, the write reasons that a
     * sign-off does NOT replace (everything but the tests box and the positive
     * sentence), the authn / authz / ownership / read_write statements and the
     * runtime flags. Adding or removing tests never changes it.
     *
     * @param  array<string, mixed>  $op  A discovery report operation.
     */
    public function ofWrite(array $op): string
    {
        return 'sha256:'.hash('sha256', Canonical::json($this->writeComponents($op)));
    }

    /**
     * Digest a destructive sign-off is pinned to (ADR 0015 §2.C): the write components plus the soft-delete proof
     * (verdict, model, parameter, trait chain, cascades, binding notes, reasons) and what runtime traces contradicted.
     * Adding a test never changes it; a new trait, hook, binder note, authorization/ownership change or a new
     * contradiction does.
     *
     * @param  array<string, mixed>  $op  A discovery report operation.
     */
    public function ofDestructive(array $op): string
    {
        $soft = is_array($op['soft_delete'] ?? null) ? $op['soft_delete'] : [];
        $list = static function (string $key) use ($soft): array {
            $values = array_values(array_map('strval', array_filter(is_array($soft[$key] ?? null) ? $soft[$key] : [], 'is_scalar')));
            sort($values);

            return $values;
        };

        $dynamic = is_array($op['dynamic'] ?? null) && is_array($op['dynamic']['contradicted_by'] ?? null)
            ? array_values(array_map('strval', array_filter($op['dynamic']['contradicted_by'], 'is_scalar')))
            : [];
        sort($dynamic);

        return 'sha256:'.hash('sha256', Canonical::json($this->writeComponents($op) + [
            'soft_delete' => [
                'verdict' => is_string($soft['verdict'] ?? null) ? $soft['verdict'] : null,
                'model' => is_string($soft['model'] ?? null) ? $soft['model'] : null,
                'param' => is_string($soft['param'] ?? null) ? $soft['param'] : null,
                'placeholder' => is_string($soft['placeholder'] ?? null) ? $soft['placeholder'] : null,
                'trait_chain' => $list('trait_chain'),
                'unverified' => $list('unverified'),
                'cascades' => $list('cascades'),
                'binding_notes' => $list('binding_notes'),
                'reasons' => $list('reasons'),
            ],
            'contradicted_by' => $dynamic,
            'soft_delete_contradicted_by' => $list('contradicted_by'),
        ]));
    }

    /**
     * @param  array<string, mixed>  $op
     * @return array<string, mixed>
     */
    private function writeComponents(array $op): array
    {
        $evidence = [];
        foreach (is_array($op['evidence'] ?? null) ? $op['evidence'] : [] as $e) {
            if (is_array($e) && ($e['source'] ?? 'static') !== 'dynamic' && in_array($e['category'] ?? null, self::CATEGORIES, true)) {
                $evidence[] = [
                    'category' => (string) $e['category'],
                    'strength' => (string) ($e['strength'] ?? ''),
                    'statement' => (string) ($e['statement'] ?? ''),
                ];
            }
        }

        usort($evidence, static fn (array $a, array $b): int => strcmp(json_encode($a) ?: '', json_encode($b) ?: ''));

        $flags = is_array($op['dynamic'] ?? null) && is_array($op['dynamic']['flags'] ?? null)
            ? array_map('strval', array_filter($op['dynamic']['flags'], 'is_scalar'))
            : [];
        sort($flags);

        return [
            'kind' => $op['kind'] ?? null,
            'has_conflict' => ($op['has_conflict'] ?? true) !== false,
            'write_reasons' => WriteGate::otherReasons($op),
            'evidence' => $evidence,
            'flags' => array_values($flags),
        ];
    }
}
