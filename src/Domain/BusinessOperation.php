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
     */
    public function __construct(
        public readonly string $slug,
        public readonly string $title,
        public readonly ?string $description,
        public readonly OperationKind $kind,
        public readonly array $entryPoints,
        public readonly array $parameters,
        public readonly array $evidence,
        public readonly Completeness $completeness,
        public readonly Eligibility $eligibility,
        public readonly array $groupingNotes = [],
    ) {}

    /**
     * @return list<Evidence>
     */
    public function evidenceByCategory(EvidenceCategory $category): array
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
        return [
            'slug' => $this->slug,
            'title' => $this->title,
            'description' => $this->description,
            'kind' => $this->kind->value,
            'entry_points' => array_map(static fn (EntryPoint $e): array => $e->toArray(), $this->entryPoints),
            'parameters' => array_map(static fn (Parameter $p): array => $p->toArray(), $this->parameters),
            'evidence' => array_map(static fn (Evidence $e): array => $e->toArray(), $this->evidence),
            'completeness' => $this->completeness->toArray(),
            'eligibility' => $this->eligibility->toArray(),
            'grouping_notes' => $this->groupingNotes,
            'has_conflict' => $this->hasConflict(),
        ];
    }
}
