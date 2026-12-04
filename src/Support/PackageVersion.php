<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Support;

use Composer\InstalledVersions;

/**
 * The installed version of this package, read from Composer's runtime metadata
 * (no hand-maintained constant that can drift from the git tag).
 */
final class PackageVersion
{
    public const PACKAGE = 'mohamedfayez/laravel-ai-assistant';

    public static function get(): string
    {
        try {
            if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::PACKAGE)) {
                return (string) InstalledVersions::getPrettyVersion(self::PACKAGE);
            }
        } catch (\Throwable) {
            // Fall through: metadata unavailable (e.g. very old Composer).
        }

        return 'unknown';
    }
}
