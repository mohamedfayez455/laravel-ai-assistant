<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

/**
 * The soft-delete evidence of one kind = destructive operation (ADR 0015 §1): `operations[].soft_delete` in the
 * discovery report. Plain data. It feeds the destructive review gates and never eligibility or completeness.
 */
final class SoftDeleteVerdict
{
    public const SOFT = 'soft';

    public const HARD = 'hard';

    public const BULK = 'bulk';

    public const UNKNOWN = 'unknown';

    public const CONTRADICTED = 'contradicted';

    /**
     * @param  list<string>  $traitChain  Model, then the classes/traits down to SoftDeletes.
     * @param  list<string>  $unverified  Parents/traits outside the indexed code that the walk could not read.
     * @param  list<string>  $cascades  Deletes seen in deleting/deleted hooks (notes).
     * @param  list<string>  $bindingNotes
     * @param  list<string>  $reasons
     * @param  ?array{file: string, line: int}  $site
     * @param  list<string>  $contradictedBy  `test/file.php:line` of the runtime observations (C3).
     */
    public function __construct(
        public string $verdict,
        public ?string $model = null,
        public ?string $param = null,
        public ?string $placeholder = null,
        public array $traitChain = [],
        public array $unverified = [],
        public array $cascades = [],
        public array $bindingNotes = [],
        public array $reasons = [],
        public ?array $site = null,
        public array $contradictedBy = [],
    ) {}

    public function isSoft(): bool
    {
        return $this->verdict === self::SOFT;
    }

    /**
     * @param  list<string>  $citations
     */
    public function contradicted(array $citations): self
    {
        $copy = clone $this;
        $copy->verdict = self::CONTRADICTED;
        $copy->contradictedBy = $citations;
        $copy->reasons = ['runtime traces observed a SQL DELETE for this route'];

        return $copy;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'verdict' => $this->verdict,
            'model' => $this->model,
            'param' => $this->param,
            'placeholder' => $this->placeholder,
            'trait_chain' => $this->traitChain,
            'unverified' => $this->unverified,
            'cascades' => $this->cascades,
            'binding_notes' => $this->bindingNotes,
            'reasons' => $this->reasons,
            'site' => $this->site,
            'contradicted_by' => $this->contradictedBy,
        ];
    }
}
