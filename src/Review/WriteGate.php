<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use MohamedFayez\AiAssistant\Discovery\EligibilityEvaluator;

/**
 * The discovery gates a write must pass before a developer sign-off can publish it
 * (ADR 0013 §1.A). Not configurable. A sign-off may stand in for the tests box and
 * for nothing else: every write reason must be the positive sentence (write_ok) or
 * one of the two test-box sentences, so any other (or reworded, unknown) reason
 * refuses.
 */
final class WriteGate
{
    /**
     * Why this operation can never be published as a write, or null when every gate passes.
     *
     * @param  array<string, mixed>  $op  A discovery report operation.
     */
    public function refusal(array $op): ?string
    {
        $kind = $op['kind'] ?? null;

        if ($kind !== 'write') {
            return 'write gate: the operation is kind='.(is_string($kind) ? $kind : 'unknown').' (only kind=write can be published)';
        }

        if (($op['has_conflict'] ?? true) !== false) {
            return 'write gate: the operation has an unresolved discovery conflict';
        }

        $runtime = RuntimeFlags::crossOwnerRefusal($op);
        if ($runtime !== null) {
            return 'write gate: '.preg_replace('/^force refused: /', '', $runtime);
        }

        $reason = $this->reasonRefusal($op);

        return $reason === null ? null : 'write gate: '.$reason;
    }

    /**
     * The write-reason part of the gate (every reason must be the positive sentence or a test-box sentence), without
     * a prefix. Shared with the destructive gate, which applies the same rule to its operations (ADR 0015).
     *
     * @param  array<string, mixed>  $op
     */
    public function reasonRefusal(array $op): ?string
    {
        $eligibility = is_array($op['eligibility'] ?? null) ? $op['eligibility'] : [];
        $writeOk = ($eligibility['write_ok'] ?? false) === true;
        $reasons = is_array($eligibility['write_reasons'] ?? null) ? $eligibility['write_reasons'] : [];

        if ($reasons === [] && ! $writeOk) {
            return 'discovery gave no write reasons';
        }

        foreach ($reasons as $reason) {
            if (! is_string($reason)) {
                return 'malformed write reason';
            }

            if ($writeOk && $reason === EligibilityEvaluator::REASON_WRITE_OK) {
                continue;
            }

            if ($reason === EligibilityEvaluator::REASON_TESTS_WEAK || $reason === EligibilityEvaluator::REASON_TESTS_NONE) {
                continue;
            }

            return $reason;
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
        return ($op['eligibility']['write_ok'] ?? false) === true;
    }

    /**
     * The write reasons that are neither the positive sentence nor a test-box sentence
     * (what a sign-off does NOT replace). Used by the evidence digest.
     *
     * @param  array<string, mixed>  $op
     * @return list<string>
     */
    public static function otherReasons(array $op): array
    {
        $out = [];

        foreach ((array) ($op['eligibility']['write_reasons'] ?? []) as $reason) {
            if (is_scalar($reason) && ! in_array((string) $reason, [EligibilityEvaluator::REASON_TESTS_WEAK, EligibilityEvaluator::REASON_TESTS_NONE, EligibilityEvaluator::REASON_WRITE_OK], true)) {
                $out[] = (string) $reason;
            }
        }

        sort($out);

        return $out;
    }
}
