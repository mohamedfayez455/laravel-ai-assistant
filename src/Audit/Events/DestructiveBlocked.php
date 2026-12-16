<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

use MohamedFayez\AiAssistant\Confirmation\ConfirmationView;

/**
 * Dispatched when the delete sentinel tripped during a confirmed deletion (a hard delete was blocked, or a SQL DELETE was
 * detected) and the tool was suspended. `record` is the audit line (violation, table, blocked, suspended; never a value);
 * `confirmation` is the payload-free view.
 */
final class DestructiveBlocked
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record, public ?ConfirmationView $confirmation = null) {}
}
