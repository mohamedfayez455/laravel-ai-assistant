<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use MohamedFayez\AiAssistant\Contracts\Review\OverrideRepository;
use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Support\AtomicFile;
use MohamedFayez\AiAssistant\Support\FileLock;

/**
 * overrides.json on disk. Writes are atomic (temp file + rename) and the
 * read-modify-write cycle is held under the review lock.
 */
final class FileOverrideRepository implements OverrideRepository
{
    public function __construct(private string $path, private FileLock $lock) {}

    public function path(): string
    {
        return $this->path;
    }

    public function load(): OverrideSet
    {
        clearstatcache(true, $this->path);

        if (! file_exists($this->path)) {
            return OverrideSet::empty();
        }

        $json = is_file($this->path) ? @file_get_contents($this->path) : false;

        if ($json === false) {
            throw new InvalidOverrides('overrides file is unreadable: '.$this->path);
        }

        try {
            return OverrideSet::parse($json);
        } catch (InvalidOverrides $e) {
            throw new InvalidOverrides($this->path.': '.$e->getMessage(), 0, $e);
        }
    }

    public function save(OverrideSet $set): void
    {
        $this->lock->run(function () use ($set): void {
            $dir = dirname($this->path);
            if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                throw new InvalidOverrides('could not create '.$dir);
            }

            if (! AtomicFile::put($this->path, $set->toJson())) {
                throw new InvalidOverrides('could not write '.$this->path);
            }
        });
    }

    public function update(callable $change): OverrideSet
    {
        return $this->lock->run(function () use ($change): OverrideSet {
            $this->save($change($this->load()));

            return $this->load();
        });
    }
}
