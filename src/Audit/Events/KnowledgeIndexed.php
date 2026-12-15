<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

/**
 * Dispatched after `ai:knowledge index`. Carries counts only.
 */
final class KnowledgeIndexed
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record) {}
}
