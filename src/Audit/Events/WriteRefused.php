<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

/**
 * Dispatched when a confirmation operation was refused. Carries the audit record only (a reason code, never values).
 */
final class WriteRefused
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record) {}
}
