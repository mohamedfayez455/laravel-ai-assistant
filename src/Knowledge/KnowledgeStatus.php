<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge;

/**
 * What `ai:knowledge status` prints.
 */
final class KnowledgeStatus
{
    /**
     * @param  list<string>  $sources
     * @param  list<array{file: string, state: string, tenant: ?string, detail: string, documents: int, chunks: int, bytes: int, generated_at: ?string}>  $partitions  state: ok|stale|tampered
     * @param  list<array{path: string, reason: string}>  $skipped  from the last index run (catalog.json)
     * @param  list<string>  $warnings
     */
    public function __construct(
        public bool $enabled,
        public array $sources,
        public array $partitions,
        public array $skipped,
        public array $warnings,
    ) {}

    public function healthy(): bool
    {
        if ($this->partitions === []) {
            return false;
        }

        foreach ($this->partitions as $partition) {
            if ($partition['state'] !== 'ok') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'sources' => $this->sources,
            'partitions' => $this->partitions,
            'skipped' => $this->skipped,
            'warnings' => $this->warnings,
        ];
    }
}
