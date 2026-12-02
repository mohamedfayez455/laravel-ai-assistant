<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * The trust level of a single piece of extracted information.
 *
 * These levels are categorical and evidence-linked. They are NOT invented
 * confidence percentages: a strength is assigned only from what the analyzers
 * could deterministically observe (and how many independent signals agreed).
 */
enum EvidenceStrength: string
{
    /** Directly present in the code and deterministically extracted (AST fact). */
    case VerifiedFact = 'verified_fact';

    /** Two or more independent deterministic signals agree. */
    case StrongInference = 'strong_inference';

    /** A single soft signal (e.g. naming only). */
    case WeakInference = 'weak_inference';

    /** No evidence found. The engine says so instead of guessing. */
    case Unknown = 'unknown';

    /** Contradictory evidence across sources. */
    case Conflict = 'conflict';

    public function rank(): int
    {
        return match ($this) {
            self::VerifiedFact => 4,
            self::StrongInference => 3,
            self::WeakInference => 2,
            self::Unknown => 1,
            self::Conflict => 0,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::VerifiedFact => 'Verified fact',
            self::StrongInference => 'Strong inference',
            self::WeakInference => 'Weak inference',
            self::Unknown => 'Unknown',
            self::Conflict => 'Conflict',
        };
    }
}
