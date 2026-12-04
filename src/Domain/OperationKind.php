<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * Read/write classification of a business operation.
 *
 * Classification is evidence-based (HTTP verb + detected persistence / side
 * effects). When evidence is insufficient the kind is Unknown — never guessed.
 *
 * Implemented as string constants (not a native enum) to support PHP 8.0.
 */
final class OperationKind
{
    public const Read = 'read';

    public const Write = 'write';

    public const Destructive = 'destructive';

    public const Admin = 'admin';

    public const Unknown = 'unknown';

    public const ALL = [self::Read, self::Write, self::Destructive, self::Admin, self::Unknown];

    public static function isValid(string $kind): bool
    {
        return in_array($kind, self::ALL, true);
    }

    public static function isWrite(string $kind): bool
    {
        return $kind === self::Write || $kind === self::Destructive;
    }

    public static function label(string $kind): string
    {
        return ucfirst($kind);
    }
}
