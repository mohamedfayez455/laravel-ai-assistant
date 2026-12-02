<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * What aspect of an operation a piece of evidence speaks to.
 */
enum EvidenceCategory: string
{
    case EntryPoint = 'entry_point';
    case Parameter = 'parameter';
    case Validation = 'validation';
    case Authentication = 'authentication';
    case Authorization = 'authorization';
    case Ownership = 'ownership';
    case ReadWrite = 'read_write';
    case SideEffect = 'side_effect';
    case Relation = 'relation';
    case StateTransition = 'state_transition';
    case Test = 'test';
    case Grouping = 'grouping';

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
