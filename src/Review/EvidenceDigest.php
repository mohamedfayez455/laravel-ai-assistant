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

        return 'sha256:'.hash('sha256', Canonical::json([
            'kind' => $op['kind'] ?? null,
            'has_conflict' => ($op['has_conflict'] ?? true) !== false,
            'write_reasons' => WriteGate::otherReasons($op),
            'evidence' => $evidence,
            'flags' => array_values($flags),
        ]));
    }
}
