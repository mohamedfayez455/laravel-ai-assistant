<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * What aspect of an operation a piece of evidence speaks to.
 *
 * Implemented as string constants (not a native enum) to support PHP 8.0.
 */
final class EvidenceCategory
{
    public const EntryPoint = 'entry_point';

    public const Parameter = 'parameter';

    public const Validation = 'validation';

    public const Authentication = 'authentication';

    public const Authorization = 'authorization';

    public const Ownership = 'ownership';

    public const ReadWrite = 'read_write';

    public const SideEffect = 'side_effect';

    public const Relation = 'relation';

    public const StateTransition = 'state_transition';

    public const Test = 'test';

    public const Grouping = 'grouping';

    public const ALL = [
        self::EntryPoint, self::Parameter, self::Validation, self::Authentication,
        self::Authorization, self::Ownership, self::ReadWrite, self::SideEffect,
        self::Relation, self::StateTransition, self::Test, self::Grouping,
    ];

    public static function isValid(string $category): bool
    {
        return in_array($category, self::ALL, true);
    }

    public static function label(string $category): string
    {
        return ucwords(str_replace('_', ' ', $category));
    }
}
