<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Exceptions;

/**
 * A partition file is not used: `stale` (format, schema, tokenizer, chunker or config differ; run
 * ai:knowledge index) or `tampered` (size, hash, signature, tenant or partition do not verify).
 */
final class PartitionRefused extends \RuntimeException
{
    public const STALE = 'stale';

    public const TAMPERED = 'tampered';

    public function __construct(public string $state, string $detail)
    {
        parent::__construct($detail);
    }
}
