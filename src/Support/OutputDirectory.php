<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Support;

/**
 * Creates output directories. Directories the package creates under the host's
 * storage get a `.gitignore` containing `*`, so generated reports and cache
 * never show up in the host project's `git status`.
 */
final class OutputDirectory
{
    public static function ensure(string $dir, bool $ignoreInGit = true): bool
    {
        if (is_dir($dir)) {
            return true;
        }

        if (! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return false;
        }

        if ($ignoreInGit) {
            @file_put_contents(rtrim($dir, '/').'/.gitignore', "*\n");
        }

        return true;
    }
}
