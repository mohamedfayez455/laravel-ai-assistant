<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Audit\Events;

use MohamedFayez\AiAssistant\Confirmation\ConfirmationView;

/**
 * Dispatched when a write was proposed (a pending confirmation exists). `record` is the audit line (field NAMES and
 * a keyed payload digest, never values); `confirmation` is a payload-free view (ids, state, field NAMES, payload sha256;
 * no payload or field values), so an event listener never receives the user's data.
 */
final class WriteProposed
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function __construct(public array $record, public ?ConfirmationView $confirmation = null) {}
}
