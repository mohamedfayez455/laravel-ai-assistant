<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

/**
 * Lock A of ADR 0015 §2: the discovery gates a destructive operation must pass before a developer sign-off can
 * publish it. Not configurable. It reuses the write gate's reason logic (ownership and in-code authorization are
 * required exactly as for writes; only the tests box can be replaced by the sign-off) and adds the soft-delete proof.
 */
final class DestructiveGate
{
    /**
     * Why this operation can never be published as a destructive tool, or null when every gate passes.
     *
     * @param  array<string, mixed>  $op  A discovery report operation.
     */
    public function refusal(array $op): ?string
    {
        $kind = $op['kind'] ?? null;

        if ($kind !== 'destructive') {
            return 'destructive gate: the operation is kind='.(is_string($kind) ? $kind : 'unknown').' (only kind=destructive can be published as a destructive tool)';
        }

        if (($op['has_conflict'] ?? true) !== false) {
            return 'destructive gate: the operation has an unresolved discovery conflict';
        }

        $runtime = RuntimeFlags::crossOwnerRefusal($op);
        if ($runtime !== null) {
            return 'destructive gate: '.preg_replace('/^force refused: /', '', $runtime);
        }

        $reason = (new WriteGate)->reasonRefusal($op);
        if ($reason !== null) {
            return 'destructive gate: '.$reason;
        }

        $soft = $op['soft_delete'] ?? null;

        if (! is_array($soft)) {
            return 'destructive gate: the discovery report has no soft-delete proof; re-run ai:discover';
        }

        $verdict = $soft['verdict'] ?? null;

        if ($verdict !== 'soft') {
            $reasons = is_array($soft['reasons'] ?? null) ? $soft['reasons'] : [];
            $first = isset($reasons[0]) && is_string($reasons[0]) ? $reasons[0] : 'no reason given';

            return 'destructive gate: not a provable soft delete ('.(is_string($verdict) ? $verdict : 'unknown').'): '.$first;
        }

        $contradicted = $soft['contradicted_by'] ?? null;

        if ($contradicted !== []) {
            $first = is_array($contradicted) && isset($contradicted[0]) && is_string($contradicted[0]) ? $contradicted[0] : 'unknown test';

            return 'destructive gate: runtime traces observed a SQL DELETE for this route ('.$first.')';
        }

        return null;
    }

    /**
     * Did discovered evidence (not a sign-off) satisfy the tests box?
     *
     * @param  array<string, mixed>  $op
     */
    public function testsSatisfied(array $op): bool
    {
        return (new WriteGate)->testsSatisfied($op);
    }
}
