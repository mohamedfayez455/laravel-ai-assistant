<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * One extracted statement about an operation, with its trust level and the
 * source locations it is grounded in.
 */
final class Evidence
{
    /**
     * @param  list<Citation>  $citations
     */
    public function __construct(
        public readonly EvidenceCategory $category,
        public readonly EvidenceStrength $strength,
        public readonly string $statement,
        public readonly array $citations = [],
    ) {
        // Invariant: anything other than Unknown must be grounded in a source.
        if ($strength !== EvidenceStrength::Unknown && $citations === []) {
            throw new \InvalidArgumentException(
                'Non-Unknown evidence must carry at least one citation: '.$statement
            );
        }
    }

    /**
     * @param  list<Citation>  $citations
     */
    public static function fact(EvidenceCategory $category, string $statement, array $citations = []): self
    {
        return new self($category, EvidenceStrength::VerifiedFact, $statement, $citations);
    }

    /**
     * @param  list<Citation>  $citations
     */
    public static function strong(EvidenceCategory $category, string $statement, array $citations = []): self
    {
        return new self($category, EvidenceStrength::StrongInference, $statement, $citations);
    }

    /**
     * @param  list<Citation>  $citations
     */
    public static function weak(EvidenceCategory $category, string $statement, array $citations = []): self
    {
        return new self($category, EvidenceStrength::WeakInference, $statement, $citations);
    }

    public static function unknown(EvidenceCategory $category, string $statement): self
    {
        return new self($category, EvidenceStrength::Unknown, $statement, []);
    }

    /**
     * @param  list<Citation>  $citations
     */
    public static function conflict(EvidenceCategory $category, string $statement, array $citations = []): self
    {
        return new self($category, EvidenceStrength::Conflict, $statement, $citations);
    }

    public function isUnknown(): bool
    {
        return $this->strength === EvidenceStrength::Unknown;
    }

    public function isConflict(): bool
    {
        return $this->strength === EvidenceStrength::Conflict;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'category' => $this->category->value,
            'strength' => $this->strength->value,
            'statement' => $this->statement,
            'citations' => array_map(static fn (Citation $c): array => $c->toArray(), $this->citations),
        ];
    }
}
