<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * Read/write classification of a business operation.
 *
 * Classification is evidence-based (HTTP verb + detected persistence / side
 * effects). When evidence is insufficient the kind is Unknown — never guessed.
 */
enum OperationKind: string
{
    case Read = 'read';
    case Write = 'write';
    case Destructive = 'destructive';
    case Admin = 'admin';
    case Unknown = 'unknown';

    public function isWrite(): bool
    {
        return $this === self::Write || $this === self::Destructive;
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
