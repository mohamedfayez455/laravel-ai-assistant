<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

use MohamedFayez\AiAssistant\Execution\ToolResult;

/**
 * What confirm() returns: the confirmation (state `completed`), the redacted host result, whether the
 * change happened (`performed`: yes / no / unknown) and whether this is a replay of a stored outcome.
 * Whatever the host answered (even a 422 or a 500) is an outcome, not an exception: the confirmation
 * is consumed either way.
 */
final class ConfirmationOutcome
{
    public function __construct(
        public PendingConfirmation $confirmation,
        public ToolResult $result,
        public string $performed,
        public bool $replayed = false,
    ) {}

    /**
     * The confirm endpoint's JSON body.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'confirmation' => $this->confirmation->toPublicArray(),
            'result' => $this->result->toArray(),
            'performed' => $this->performed,
            'replayed' => $this->replayed,
        ];
    }
}
