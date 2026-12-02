<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * A single input parameter of an operation, extracted from route segments,
 * FormRequest rules or method signatures.
 */
final class Parameter
{
    /**
     * @param  string|null  $type  Declared/inferred type, when known.
     * @param  string  $source  'route' | 'form_request' | 'signature' | 'query'
     * @param  bool  $isIdentity  True for caller-identity fields (user_id,
     *                            company_id, tenant_id...) which must be
     *                            injected server-side, never trusted from input.
     * @param  list<Citation>  $citations
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $type,
        public readonly bool $required,
        public readonly string $source,
        public readonly bool $isIdentity = false,
        public readonly array $citations = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type,
            'required' => $this->required,
            'source' => $this->source,
            'is_identity' => $this->isIdentity,
            'citations' => array_map(static fn (Citation $c): array => $c->toArray(), $this->citations),
        ];
    }
}
