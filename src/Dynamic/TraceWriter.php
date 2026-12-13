<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Dynamic;

use MohamedFayez\AiAssistant\Support\OutputDirectory;

/**
 * Appends records to this process's trace file. The file name is derived from the
 * process (pid + start time), so no state is needed to find it again; the header is
 * created exactly once (`x` mode) and records are appended under LOCK_EX.
 */
class TraceWriter
{
    private const TRUNCATED = '{"type":"truncated"}';

    /**
     * @param  array<string, mixed>  $header
     */
    public function __construct(
        private string $dir,
        private int $maxFileBytes,
        private array $header,
    ) {}

    public function path(): string
    {
        return rtrim($this->dir, '/').'/'.TraceFormat::fileName();
    }

    /**
     * @param  array<string, mixed>  $record
     * @return bool False when the record was not written (too large, over the file cap, I/O error).
     */
    public function append(array $record): bool
    {
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($line === false || strlen($line) > TraceFormat::MAX_LINE_BYTES) {
            return false;
        }

        $path = $this->path();
        clearstatcache(true, $path);
        if (! $this->ensureFile($path)) {
            return false;
        }

        $handle = $this->openForAppend($path);
        if ($handle === null) {
            return false;
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                return false;
            }

            $size = (int) (fstat($handle)['size'] ?? 0);
            if ($size + strlen($line) + 1 > $this->maxFileBytes) {
                if (! $this->endsWithTruncated($path)) {
                    fwrite($handle, self::TRUNCATED."\n");
                }

                return false;
            }

            return fwrite($handle, $line."\n") !== false;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Opens the trace file for appending, refusing symlinks: the path must not be a link, and
     * the opened handle must be the very file the path names (no swap between check and open).
     *
     * @return resource|null
     */
    private function openForAppend(string $path)
    {
        if (is_link($path)) {
            return null;
        }

        $handle = @fopen($path, 'ab');
        if ($handle === false) {
            return null;
        }

        $link = @lstat($path);
        $open = fstat($handle);
        if ($link === false || $open === false || ($link['mode'] & 0170000) === 0120000
            || $link['ino'] !== $open['ino'] || $link['dev'] !== $open['dev']) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    private function ensureFile(string $path): bool
    {
        if (is_link($path)) {
            return false;
        }

        if (is_file($path)) {
            return true;
        }

        if (! OutputDirectory::ensure($this->dir)) {
            return false;
        }

        // `x`: created exactly once, and never opens an existing file or a link planted in its place.
        $handle = @fopen($path, 'x');
        if ($handle !== false) {
            $header = json_encode(['type' => 'header'] + $this->header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            fwrite($handle, ($header === false ? '{"type":"header"}' : $header)."\n");
            fclose($handle);
        }

        return is_file($path) && ! is_link($path);
    }

    private function endsWithTruncated(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        $length = strlen(self::TRUNCATED) + 1;
        fseek($handle, -$length, SEEK_END);
        $tail = (string) fread($handle, $length);
        fclose($handle);

        return $tail === self::TRUNCATED."\n";
    }
}
