<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Index;

/**
 * A verified, decoded partition. Immutable.
 */
final class Partition
{
    /**
     * @param  array<string, mixed>  $header
     * @param  list<array<string, mixed>>  $documents
     * @param  list<array<string, mixed>>  $chunks
     * @param  array<string, list<array{0: int, 1: int}>>  $postings  term => [[chunk, tf], ...]; keys may be
     *                                                                integers for numeric terms, always cast iterated keys to string
     */
    public function __construct(
        private string $name,
        private ?string $tenant,
        private array $header,
        private array $documents,
        private array $chunks,
        private array $postings,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function tenant(): ?string
    {
        return $this->tenant;
    }

    /**
     * @return array<string, mixed>
     */
    public function header(): array
    {
        return $this->header;
    }

    public function inputFingerprint(): string
    {
        return (string) ($this->header['input_fingerprint'] ?? '');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function documents(): array
    {
        return $this->documents;
    }

    /**
     * @return array<string, mixed>
     */
    public function chunk(int $index): array
    {
        return $this->chunks[$index];
    }

    public function chunkCount(): int
    {
        return count($this->chunks);
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    public function postings(string $term): array
    {
        return $this->postings[$term] ?? [];
    }

    public function termCount(): int
    {
        return count($this->postings);
    }
}
