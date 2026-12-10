<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Support\OutputDirectory;

/**
 * Append-only JSONL journal of review actions and publishes. Unlike logs and
 * events, journal writes are NOT best-effort: an action that cannot be
 * journalled must not happen. Records never contain tool arguments.
 */
final class ReviewJournal
{
    public function __construct(private string $path) {}

    /**
     * @throws ReviewRefused
     */
    public function assertWritable(): void
    {
        if (! OutputDirectory::ensure(dirname($this->path))) {
            throw new ReviewRefused('The review journal is not writable: '.$this->path);
        }

        $handle = @fopen($this->path, 'a');
        if ($handle === false) {
            throw new ReviewRefused('The review journal is not writable: '.$this->path);
        }

        fclose($handle);
    }

    /**
     * @param  array<string, mixed>  $record
     *
     * @throws ReviewRefused
     */
    public function append(array $record): void
    {
        $this->assertWritable();

        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($line === false || @file_put_contents($this->path, $line."\n", FILE_APPEND | LOCK_EX) !== strlen($line) + 1) {
            throw new ReviewRefused('Could not append to the review journal: '.$this->path);
        }
    }

    /**
     * The newest `$limit` records (oldest first), optionally those touching one slug.
     *
     * @return list<array<string, mixed>>
     */
    public function read(?string $slug = null, int $limit = 50): array
    {
        $lines = is_file($this->path) ? (@file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $out = [];

        foreach ($lines as $line) {
            $record = json_decode($line, true);

            if (! is_array($record)) {
                continue;
            }

            if ($slug !== null && ! $this->touches($record, $slug)) {
                continue;
            }

            $out[] = $record;
        }

        return array_slice($out, -max(1, $limit));
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function touches(array $record, string $slug): bool
    {
        if (($record['slug'] ?? null) === $slug) {
            return true;
        }

        foreach (['added', 'removed', 'changed', 'forced'] as $key) {
            if (is_array($record[$key] ?? null) && in_array($slug, $record[$key], true)) {
                return true;
            }
        }

        return false;
    }
}
