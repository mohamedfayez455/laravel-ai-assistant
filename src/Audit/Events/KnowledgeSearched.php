<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

/**
 * Dispatched after every knowledge search. Carries counts and chunk ids, never excerpt text (and the
 * raw query only when `knowledge.log_queries` is on).
 */
final class KnowledgeSearched
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record) {}
}
