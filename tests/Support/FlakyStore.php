<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Support;

use Illuminate\Cache\ArrayStore;

/**
 * An in-memory cache store that can misbehave on demand and counts every touch.
 */
final class FlakyStore extends ArrayStore
{
    /** Throw from increment(). */
    public bool $failIncrement = false;

    /** Return false from the next N increment() calls (a key evicted between add and increment). */
    public int $falseIncrements = 0;

    /** Let N more increment() calls succeed, then throw (null = off). */
    public ?int $failAfterIncrements = null;

    public int $touches = 0;

    public function get($key)
    {
        $this->touches++;

        return parent::get($key);
    }

    public function put($key, $value, $seconds)
    {
        $this->touches++;

        return parent::put($key, $value, $seconds);
    }

    public function increment($key, $value = 1)
    {
        $this->touches++;

        if ($this->failAfterIncrements !== null && $this->failAfterIncrements-- <= 0) {
            throw new \RuntimeException('store down');
        }

        if ($this->failIncrement) {
            throw new \RuntimeException('store down');
        }

        if ($this->falseIncrements > 0) {
            $this->falseIncrements--;

            return false;
        }

        return parent::increment($key, $value);
    }

    public function decrement($key, $value = 1)
    {
        $this->touches++;

        // Not parent::decrement(): ArrayStore implements it through $this->increment(), which may be failing on purpose.
        return parent::increment($key, $value * -1);
    }

    public function forget($key)
    {
        $this->touches++;

        return parent::forget($key);
    }
}
