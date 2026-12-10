<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

/**
 * Dispatched after a tool manifest is published or rolled back.
 */
final class ToolsPublished
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record) {}
}
