<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Exceptions;

/**
 * A document is not indexed. Carries the machine-readable reason (e.g. `secret_detected`).
 */
final class DocumentSkipped extends \RuntimeException
{
    public function __construct(public string $reason, string $detail = '')
    {
        parent::__construct($detail !== '' ? $reason.': '.$detail : $reason);
    }
}
