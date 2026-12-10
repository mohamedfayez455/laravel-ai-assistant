<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Support;

/**
 * Atomic file replacement: a temp file (tempnam) in the SAME directory, written
 * under LOCK_EX, given the old file's mode, then renamed over the target.
 * Pure function, no state.
 */
final class AtomicFile
{
    public static function put(string $path, string $contents): bool
    {
        $dir = dirname($path);
        $tmp = @tempnam($dir, '.tmp');

        if ($tmp === false) {
            return false;
        }

        // tempnam() silently falls back to the system temp dir when $dir is not writable.
        if (realpath(dirname($tmp)) !== realpath($dir)) {
            @unlink($tmp);

            return false;
        }

        $mode = is_file($path) ? (fileperms($path) & 0777) : (0666 & ~umask());

        if (@file_put_contents($tmp, $contents, LOCK_EX) !== strlen($contents) || ! @chmod($tmp, $mode) || ! @rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }
}
