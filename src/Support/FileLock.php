<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Support;

use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;

/**
 * Exclusive advisory lock (`flock`) around a critical section. Instance based
 * (no static state) and re-entrant per instance: nested run() calls on the same
 * instance reuse the held lock instead of deadlocking on a second handle.
 */
final class FileLock
{
    private int $depth = 0;

    public function __construct(private string $path, private float $timeoutSeconds = 15.0) {}

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws ReviewRefused when the lock cannot be taken in time
     */
    public function run(callable $callback)
    {
        if ($this->depth > 0) {
            return $this->nested($callback);
        }

        $dir = dirname($this->path);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new ReviewRefused('Could not create the lock directory: '.$dir);
        }

        $handle = @fopen($this->path, 'c');
        if ($handle === false) {
            throw new ReviewRefused('Could not open the lock file: '.$this->path);
        }

        try {
            $deadline = microtime(true) + $this->timeoutSeconds;

            while (! flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new ReviewRefused('Another review/publish operation holds the lock ('.$this->path.'); try again.');
                }

                usleep(20000);
            }

            return $this->nested($callback);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @return mixed
     */
    private function nested(callable $callback)
    {
        $this->depth++;

        try {
            return $callback();
        } finally {
            $this->depth--;
        }
    }
}
