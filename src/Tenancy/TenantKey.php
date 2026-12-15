<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tenancy;

/**
 * The tenant-key rule and the partition naming derived from it. Pure functions.
 *
 * A key is `^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$` without `..`; keys are case-sensitive. The
 * partition file name is a hash of the key, never the key itself.
 */
final class TenantKey
{
    public const SHARED = 'shared';

    public static function isValid(mixed $key): bool
    {
        return is_string($key)
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $key) === 1
            && ! str_contains($key, '..');
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function validate(mixed $key): string
    {
        if (! self::isValid($key)) {
            throw new \InvalidArgumentException('Invalid tenant key.');
        }

        return $key;
    }

    /**
     * `shared` for null, otherwise `tenant-<first 32 hex of sha256(key)>`.
     */
    public static function partitionName(?string $key): string
    {
        if ($key === null) {
            return self::SHARED;
        }

        return 'tenant-'.substr(hash('sha256', self::validate($key)), 0, 32);
    }

    /**
     * Does this file name look like a partition file the package writes?
     */
    public static function isPartitionFile(string $fileName): bool
    {
        return preg_match('/^(shared|tenant-[0-9a-f]{32})\.kbi$/D', $fileName) === 1;
    }
}
