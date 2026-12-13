<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Dynamic;

/**
 * The accepted observations of a trace directory, indexed by route key, plus what was
 * read and what was rejected (and why). Ordering is canonical, so the same files give
 * the same set whatever the directory order.
 */
final class TraceSet
{
    /** @var list<Observation> */
    private array $observations;

    /** @var array<string, list<Observation>> */
    private array $byRoute = [];

    /**
     * @param  list<Observation>  $observations
     * @param  list<array{name: string, sha256: string, bytes: int, records: int, invalid_lines: int, truncated: bool, env: string, created_at: string, package_version: string}>  $files  Accepted files, sorted by name.
     * @param  list<array{file: string, reason: string}>  $rejected
     * @param  list<string>  $warnings
     */
    public function __construct(
        array $observations,
        private array $files = [],
        private array $rejected = [],
        private string $path = '',
        private array $warnings = [],
    ) {
        usort($observations, static fn (Observation $a, Observation $b): int => [$a->routeKey(), $a->fingerprint()] <=> [$b->routeKey(), $b->fingerprint()]);
        $this->observations = $observations;

        foreach ($observations as $observation) {
            $this->byRoute[$observation->routeKey()][] = $observation;
        }
    }

    public static function empty(string $path = ''): self
    {
        return new self([], [], [], $path);
    }

    /** @return list<Observation> */
    public function observations(): array
    {
        return $this->observations;
    }

    /** @return list<Observation> */
    public function forRoute(string $routeKey): array
    {
        return $this->byRoute[$routeKey] ?? [];
    }

    /** @return list<string> */
    public function routeKeys(): array
    {
        return array_keys($this->byRoute);
    }

    /** @return list<array<string, mixed>> */
    public function files(): array
    {
        return $this->files;
    }

    /** @return list<array{file: string, reason: string}> */
    public function rejectedFiles(): array
    {
        return $this->rejected;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function isEmpty(): bool
    {
        return $this->files === [] && $this->rejected === [];
    }

    /** sha256 over the sorted (name, sha256) list of the accepted files. */
    public function tracesSha256(): string
    {
        $pairs = array_map(static fn (array $f): string => $f['name'].':'.$f['sha256'], $this->files);
        sort($pairs);

        return hash('sha256', implode("\n", $pairs));
    }

    /**
     * @return array{files: int, accepted_files: int, rejected_files: int, records: int, observations: int}
     */
    public function counts(): array
    {
        return [
            'files' => count($this->files) + count($this->rejected),
            'accepted_files' => count($this->files),
            'rejected_files' => count($this->rejected),
            'records' => array_sum(array_column($this->files, 'records')),
            'observations' => count($this->observations),
        ];
    }
}
