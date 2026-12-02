<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * A concrete 6-box checklist of how fully an operation is understood. This is a
 * real coverage metric, not a vibe: each box is true only when backed by
 * evidence.
 */
final class Completeness
{
    public function __construct(
        public readonly bool $entry,
        public readonly bool $params,
        public readonly bool $authz,
        public readonly bool $ownership,
        public readonly bool $risk,
        public readonly bool $tests,
    ) {}

    /**
     * @return array<string, bool>
     */
    public function boxes(): array
    {
        return [
            'entry' => $this->entry,
            'params' => $this->params,
            'authz' => $this->authz,
            'ownership' => $this->ownership,
            'risk' => $this->risk,
            'tests' => $this->tests,
        ];
    }

    public function filledCount(): int
    {
        return count(array_filter($this->boxes()));
    }

    public function score(): float
    {
        return round($this->filledCount() / count($this->boxes()), 2);
    }

    /**
     * @return list<string>
     */
    public function missing(): array
    {
        return array_values(array_keys(array_filter($this->boxes(), static fn (bool $v): bool => ! $v)));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'boxes' => $this->boxes(),
            'filled' => $this->filledCount(),
            'total' => count($this->boxes()),
            'score' => $this->score(),
            'missing' => $this->missing(),
        ];
    }
}
