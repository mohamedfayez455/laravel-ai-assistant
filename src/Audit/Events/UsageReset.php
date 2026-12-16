<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

/**
 * Dispatched when a usage counter is reset by an operator or the host (`ai:usage reset`, `UsageManager::reset*()`).
 */
final class UsageReset
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record) {}
}
