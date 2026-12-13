<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Dynamic;

/**
 * The trace file format (internal; versioned by SCHEMA_VERSION, not part of the
 * stable 1.x contract). One JSON Lines file per PHP process: line 1 is the header,
 * every further line one record. Nothing value-bearing is ever written, so the
 * only validation needed is a strict pattern per field.
 */
final class TraceFormat
{
    public const SCHEMA_VERSION = 1;

    public const FILE_PATTERN = '/^trace-\d{8}-\d{6}-\d+-[0-9a-f]{8}\.jsonl$/D';

    public const FILE_GLOB = 'trace-*.jsonl';

    /** Max bytes of one line (without the newline). */
    public const MAX_LINE_BYTES = 65536;

    /** Max entries of any list inside a record. */
    public const MAX_LIST = 50;

    public const CLASS_PATTERN = '/^[A-Za-z_\\\\][A-Za-z0-9_\\\\]{0,254}$/D';

    public const TABLE_PATTERN = '/^[A-Za-z0-9_.$-]{1,128}$/D';

    public const ABILITY_PATTERN = '/^[A-Za-z0-9_.:-]{1,128}$/D';

    public const PARAM_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D';

    public const COLUMN_PATTERN = '/^[A-Za-z0-9_]{1,64}$/D';

    public const SHA256_PATTERN = '/^[0-9a-f]{64}$/D';

    /** A route URI pattern after its `{param}` / `{param?}` / `{param:field}` placeholders are removed. */
    public const URI_LITERAL_PATTERN = '/^[A-Za-z0-9_\-.\/~%@:,*+]{1,500}$/D';

    public const URI_PLACEHOLDER_PATTERN = '/\{[A-Za-z_][A-Za-z0-9_]*(?::[A-Za-z_][A-Za-z0-9_]*)?\??\}/';

    public const MIDDLEWARE_PATTERN = '/^[A-Za-z0-9_\\\\.:,\-*|]{1,255}$/D';

    public const METHOD_PATTERN = '/^[A-Z]{3,10}$/D';

    /** Class name, optionally followed by ":channel". */
    public const NOTIFICATION_PATTERN = '/^[A-Za-z_\\\\][A-Za-z0-9_\\\\]{0,254}(:[A-Za-z0-9_\\\\.\-]{1,128})?$/D';

    /**
     * Deterministic per-process file name; the same process always computes the same name.
     */
    public static function fileName(): string
    {
        $time = isset($_SERVER['REQUEST_TIME_FLOAT']) && is_numeric($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0.0;

        return sprintf(
            'trace-%s-%d-%s.jsonl',
            gmdate('Ymd-His', (int) $time),
            (int) getmypid(),
            substr(hash('sha256', (string) $time), 0, 8),
        );
    }

    public static function isFileName(string $name): bool
    {
        return preg_match(self::FILE_PATTERN, $name) === 1;
    }

    public static function isClass(mixed $value): bool
    {
        return is_string($value) && preg_match(self::CLASS_PATTERN, $value) === 1;
    }

    public static function isTable(mixed $value): bool
    {
        return is_string($value) && preg_match(self::TABLE_PATTERN, $value) === 1;
    }

    public static function isAbility(mixed $value): bool
    {
        return is_string($value) && preg_match(self::ABILITY_PATTERN, $value) === 1;
    }

    public static function isParam(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PARAM_PATTERN, $value) === 1;
    }

    public static function isColumn(mixed $value): bool
    {
        return is_string($value) && preg_match(self::COLUMN_PATTERN, $value) === 1;
    }

    public static function isSha256(mixed $value): bool
    {
        return is_string($value) && preg_match(self::SHA256_PATTERN, $value) === 1;
    }

    public static function isUri(mixed $value): bool
    {
        if (! is_string($value) || strlen($value) > 500) {
            return false;
        }

        // Placeholders collapse to a letter, so what remains must be plain path characters:
        // a query string, an id-bearing "?x=1" or stray braces fail.
        return preg_match(self::URI_LITERAL_PATTERN, preg_replace(self::URI_PLACEHOLDER_PATTERN, 'p', $value) ?? '') === 1;
    }

    public static function isMiddleware(mixed $value): bool
    {
        return is_string($value) && preg_match(self::MIDDLEWARE_PATTERN, $value) === 1;
    }

    public static function isMethod(mixed $value): bool
    {
        return is_string($value) && preg_match(self::METHOD_PATTERN, $value) === 1;
    }

    public static function isNotification(mixed $value): bool
    {
        return is_string($value) && preg_match(self::NOTIFICATION_PATTERN, $value) === 1;
    }

    /** "Closure" or "Fqcn@method". */
    public static function isAction(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }
        if ($value === 'Closure') {
            return true;
        }
        $parts = explode('@', $value);

        return count($parts) === 2 && self::isClass($parts[0]) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $parts[1]) === 1;
    }

    /** Relative path without traversal. */
    public static function isRelativePath(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^[A-Za-z0-9_.\/\-]{1,255}$/D', $value) !== 1 || $value[0] === '/') {
            return false;
        }

        return ! in_array('..', explode('/', $value), true);
    }
}
