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
        public string $category,
        public string $strength,
        public string $statement,
        public array $citations = [],
        public string $source = EvidenceSource::Static,
    ) {
        // Without native enums (PHP 8.0 support), validate the vocabulary here.
        if (! EvidenceCategory::isValid($category)) {
            throw new \InvalidArgumentException("Unknown evidence category: {$category}");
        }
        if (! EvidenceStrength::isValid($strength)) {
            throw new \InvalidArgumentException("Unknown evidence strength: {$strength}");
        }

        if (! EvidenceSource::isValid($source)) {
            throw new \InvalidArgumentException("Unknown evidence source: {$source}");
        }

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
    public static function fact(string $category, string $statement, array $citations = []): self
    {
        return new self($category, EvidenceStrength::VerifiedFact, $statement, $citations);
    }

    /**
     * @param  list<Citation>  $citations
     */
    public static function strong(string $category, string $statement, array $citations = []): self
    {
        return new self($category, EvidenceStrength::StrongInference, $statement, $citations);
    }

    /**
     * @param  list<Citation>  $citations
     */
    public static function weak(string $category, string $statement, array $citations = []): self
    {
        return new self($category, EvidenceStrength::WeakInference, $statement, $citations);
    }

    public static function unknown(string $category, string $statement): self
    {
        return new self($category, EvidenceStrength::Unknown, $statement, []);
    }

    /**
     * @param  list<Citation>  $citations
     */
    public static function conflict(string $category, string $statement, array $citations = []): self
    {
        return new self($category, EvidenceStrength::Conflict, $statement, $citations);
    }

    public function isUnknown(): bool
    {
        return $this->strength === EvidenceStrength::Unknown;
    }

    public function isDynamic(): bool
    {
        return $this->source === EvidenceSource::Dynamic;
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
        $out = [
            'category' => $this->category,
            'strength' => $this->strength,
            'statement' => $this->statement,
            'citations' => array_map(static fn (Citation $c): array => $c->toArray(), $this->citations),
        ];

        // Static evidence serializes exactly as in 1.2.
        if ($this->isDynamic()) {
            $out['source'] = $this->source;
        }

        return $out;
    }
}
