<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * The central unit of discovery: a candidate business operation. It is NOT a
 * route — it may be realized by several routes and backed by several classes.
 *
 * Everything here is evidence-backed or explicitly Unknown. The engine never
 * asserts a business rule it cannot cite.
 */
final class BusinessOperation
{
    /**
     * @param  list<EntryPoint>  $entryPoints
     * @param  list<Parameter>  $parameters
     * @param  list<Evidence>  $evidence
     * @param  list<string>  $groupingNotes  Why routes were (or were not) merged.
     * @param  array<string, mixed>|null  $dynamic  Runtime summary (DynamicSummary::toArray()); null when no traces were ingested.
     * @param  array<string, mixed>|null  $softDelete  Soft-delete verdict (SoftDeleteVerdict::toArray()); only for kind = destructive.
     */
    public function __construct(
        public string $slug,
        public string $title,
        public ?string $description,
        public string $kind,
        public array $entryPoints,
        public array $parameters,
        public array $evidence,
        public Completeness $completeness,
        public Eligibility $eligibility,
        public array $groupingNotes = [],
        public ?array $dynamic = null,
        public ?array $softDelete = null,
    ) {}

    /**
     * @return list<Evidence>
     */
    public function evidenceByCategory(string $category): array
    {
        return array_values(array_filter(
            $this->evidence,
            static fn (Evidence $e): bool => $e->category === $category,
        ));
    }

    /**
     * @return list<Evidence>
     */
    public function conflicts(): array
    {
        return array_values(array_filter($this->evidence, static fn (Evidence $e): bool => $e->isConflict()));
    }

    /**
     * @return list<Evidence>
     */
    public function unknowns(): array
    {
        return array_values(array_filter($this->evidence, static fn (Evidence $e): bool => $e->isUnknown()));
    }

    public function hasConflict(): bool
    {
        return $this->conflicts() !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [
            'slug' => $this->slug,
            'title' => $this->title,
            'description' => $this->description,
            'kind' => $this->kind,
            'entry_points' => array_map(static fn (EntryPoint $e): array => $e->toArray(), $this->entryPoints),
            'parameters' => array_map(static fn (Parameter $p): array => $p->toArray(), $this->parameters),
            'evidence' => array_map(static fn (Evidence $e): array => $e->toArray(), $this->evidence),
            'completeness' => $this->completeness->toArray(),
            'eligibility' => $this->eligibility->toArray(),
            'grouping_notes' => $this->groupingNotes,
            'has_conflict' => $this->hasConflict(),
        ];

        if ($this->dynamic !== null) {
            $out['dynamic'] = $this->dynamic;
        }

        // Destructive operations only (ADR 0015); every other kind serialises as in 1.6.
        if ($this->softDelete !== null) {
            $out['soft_delete'] = $this->softDelete;
        }

        return $out;
    }
}
