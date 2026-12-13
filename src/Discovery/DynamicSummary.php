<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

/**
 * Per-operation aggregate of the runtime observations that matched it (ADR 0011).
 * Plain data: it never feeds eligibility, only the report (`operations[].dynamic`)
 * and the review gates (`flags`).
 */
final class DynamicSummary
{
    public const NOT_OBSERVED = 'not_observed';

    public const OBSERVED = 'observed';

    public const CORROBORATED = 'corroborated';

    public const CONTRADICTED = 'contradicted';

    public const FLAG_CROSS_OWNER_UNCHECKED = 'cross_owner_unchecked';

    /** Max test names kept in the report. */
    public const MAX_TESTS = 20;

    /**
     * @param  list<string>  $tests  "Class::method".
     * @param  array<int|string, int>  $statuses  Status code (or "none") => count.
     * @param  array{authenticated: int, guest: int}  $actors
     * @param  array<string, array{ability: string, policy: string|null, allowed: int, denied: int}>  $gates
     * @param  array{select: int, insert: int, update: int, delete: int, other: int, tables: list<string>}  $queries
     * @param  array{events: list<string>, jobs: list<string>, mail: list<string>, notifications: list<string>}  $sideEffects
     * @param  list<string>  $fakes
     * @param  list<string>  $flags
     * @param  list<string>  $corroboratedBy
     * @param  list<string>  $contradictedBy
     * @param  array<string, string>  $flagSources  Flag => "test/file.php:line" of the observation that raised it.
     */
    public function __construct(
        public int $observations = 0,
        public int $stale = 0,
        public int $clean = 0,
        public array $tests = [],
        public array $statuses = [],
        public array $actors = ['authenticated' => 0, 'guest' => 0],
        public array $gates = [],
        public array $queries = ['select' => 0, 'insert' => 0, 'update' => 0, 'delete' => 0, 'other' => 0, 'tables' => []],
        public array $sideEffects = ['events' => [], 'jobs' => [], 'mail' => [], 'notifications' => []],
        public array $fakes = [],
        public array $flags = [],
        public array $corroboratedBy = [],
        public array $contradictedBy = [],
        public array $flagSources = [],
    ) {}

    public function status(): string
    {
        if ($this->contradictedBy !== []) {
            return self::CONTRADICTED;
        }

        if (array_intersect($this->corroboratedBy, ['K2', 'K3', 'K4']) !== []) {
            return self::CORROBORATED;
        }

        return $this->observations > 0 ? self::OBSERVED : self::NOT_OBSERVED;
    }

    public function hasFlag(string $flag): bool
    {
        return in_array($flag, $this->flags, true);
    }

    /**
     * Combine the summaries of operations merged into one.
     */
    public function merge(self $other): self
    {
        $gates = $this->gates;
        foreach ($other->gates as $key => $gate) {
            if (isset($gates[$key])) {
                $gates[$key]['allowed'] += $gate['allowed'];
                $gates[$key]['denied'] += $gate['denied'];
            } else {
                $gates[$key] = $gate;
            }
        }
        ksort($gates);

        $statuses = $this->statuses;
        foreach ($other->statuses as $code => $n) {
            $statuses[$code] = ($statuses[$code] ?? 0) + $n;
        }
        ksort($statuses);

        $queries = $this->queries;
        foreach (['select', 'insert', 'update', 'delete', 'other'] as $verb) {
            $queries[$verb] += $other->queries[$verb];
        }
        $queries['tables'] = self::union($this->queries['tables'], $other->queries['tables']);

        $sideEffects = [];
        foreach (['events', 'jobs', 'mail', 'notifications'] as $key) {
            $sideEffects[$key] = self::union($this->sideEffects[$key], $other->sideEffects[$key]);
        }

        return new self(
            $this->observations + $other->observations,
            $this->stale + $other->stale,
            $this->clean + $other->clean,
            self::union($this->tests, $other->tests),
            $statuses,
            ['authenticated' => $this->actors['authenticated'] + $other->actors['authenticated'], 'guest' => $this->actors['guest'] + $other->actors['guest']],
            $gates,
            $queries,
            $sideEffects,
            self::union($this->fakes, $other->fakes),
            self::union($this->flags, $other->flags),
            self::union($this->corroboratedBy, $other->corroboratedBy),
            self::union($this->contradictedBy, $other->contradictedBy),
            $this->flagSources + $other->flagSources,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [
            'status' => $this->status(),
            'observations' => $this->observations,
            'stale_observations' => $this->stale,
            'clean_observations' => $this->clean,
            'tests' => array_slice($this->tests, 0, self::MAX_TESTS),
            'statuses' => $this->statuses,
            'actors' => $this->actors,
            'gates' => array_values($this->gates),
            'queries' => $this->queries,
            'side_effects' => $this->sideEffects,
            'fakes' => $this->fakes,
            'flags' => $this->flags,
            'corroborated_by' => $this->corroboratedBy,
            'contradicted_by' => $this->contradictedBy,
        ];

        if ($this->flagSources !== []) {
            ksort($this->flagSources);
            $out['flag_sources'] = $this->flagSources;
        }

        return $out;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<string>
     */
    private static function union(array $a, array $b): array
    {
        $all = array_values(array_unique(array_merge($a, $b)));
        sort($all, SORT_STRING);

        return $all;
    }
}
