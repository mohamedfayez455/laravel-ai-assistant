<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * Where an evidence item came from. Dynamic evidence (observed during the host's
 * own test run) can only add doubt to eligibility, never satisfy a gate.
 *
 * String constants (not a native enum) to support PHP 8.0.
 */
final class EvidenceSource
{
    public const Static = 'static';

    public const Dynamic = 'dynamic';

    public const ALL = [self::Static, self::Dynamic];

    public static function isValid(string $source): bool
    {
        return in_array($source, self::ALL, true);
    }
}
