<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge;

/**
 * What one `ai:knowledge index` run did.
 */
final class IndexReport
{
    /**
     * @param  list<array{tenant: ?string, partition: string, file: string, status: string, documents: int, chunks: int, terms: int, bytes: int, input_fingerprint: string}>  $partitions
     * @param  list<string>  $removed  partition files deleted because nothing feeds them any more
     * @param  list<array{path: string, reason: string}>  $skipped
     * @param  list<string>  $warnings
     */
    public function __construct(
        public array $partitions,
        public array $removed,
        public array $skipped,
        public array $warnings,
        public string $generatedAt,
    ) {}

    public function rebuilt(): int
    {
        return $this->countStatus('rebuilt');
    }

    public function unchanged(): int
    {
        return $this->countStatus('unchanged');
    }

    public function documents(): int
    {
        return (int) array_sum(array_column($this->partitions, 'documents'));
    }

    public function chunks(): int
    {
        return (int) array_sum(array_column($this->partitions, 'chunks'));
    }

    /**
     * @return array<string, int>
     */
    public function skippedByReason(): array
    {
        $out = [];

        foreach ($this->skipped as $skip) {
            $out[$skip['reason']] = ($out[$skip['reason']] ?? 0) + 1;
        }

        ksort($out);

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'generated_at' => $this->generatedAt,
            'partitions' => $this->partitions,
            'removed' => $this->removed,
            'skipped' => $this->skipped,
            'warnings' => $this->warnings,
        ];
    }

    private function countStatus(string $status): int
    {
        return count(array_filter($this->partitions, static fn (array $p): bool => $p['status'] === $status));
    }
}
