<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Contracts\Review;

use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Review\OverrideSet;

/**
 * Where developer overrides live. Only a filesystem implementation ships; this
 * is the seam for other stores (ADR 0006).
 */
interface OverrideRepository
{
    public function path(): string;

    /**
     * A missing store is an empty set.
     *
     * @throws InvalidOverrides when the store is unreadable or malformed
     */
    public function load(): OverrideSet;

    public function save(OverrideSet $set): void;

    /**
     * Atomic read-modify-write.
     *
     * @param  callable(OverrideSet): OverrideSet  $change
     *
     * @throws InvalidOverrides
     */
    public function update(callable $change): OverrideSet;
}
