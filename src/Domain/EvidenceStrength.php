<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * The trust level of a single piece of extracted information.
 *
 * These levels are categorical and evidence-linked. They are NOT invented
 * confidence percentages: a strength is assigned only from what the analyzers
 * could deterministically observe (and how many independent signals agreed).
 *
 * Implemented as string constants (not a native enum) to support PHP 8.0.
 */
final class EvidenceStrength
{
    /** Directly present in the code and deterministically extracted (AST fact). */
    public const VerifiedFact = 'verified_fact';

    /** Two or more independent deterministic signals agree. */
    public const StrongInference = 'strong_inference';

    /** A single soft signal (e.g. naming only). */
    public const WeakInference = 'weak_inference';

    /** No evidence found. The engine says so instead of guessing. */
    public const Unknown = 'unknown';

    /** Contradictory evidence across sources. */
    public const Conflict = 'conflict';

    public const ALL = [
        self::VerifiedFact,
        self::StrongInference,
        self::WeakInference,
        self::Unknown,
        self::Conflict,
    ];

    public static function isValid(string $strength): bool
    {
        return in_array($strength, self::ALL, true);
    }

    public static function rank(string $strength): int
    {
        switch ($strength) {
            case self::VerifiedFact: return 4;
            case self::StrongInference: return 3;
            case self::WeakInference: return 2;
            case self::Unknown: return 1;
            default: return 0;
        }
    }

    public static function label(string $strength): string
    {
        switch ($strength) {
            case self::VerifiedFact: return 'Verified fact';
            case self::StrongInference: return 'Strong inference';
            case self::WeakInference: return 'Weak inference';
            case self::Unknown: return 'Unknown';
            case self::Conflict: return 'Conflict';
            default: return $strength;
        }
    }
}
