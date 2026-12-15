<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

use MohamedFayez\AiAssistant\Confirmation\PendingConfirmation;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;

/**
 * The capability to dispatch ONE confirmed write: ConfirmationManager::confirm() issues it after it claimed the
 * confirmation, and ExecutionGateway::executeWrite() / HttpDispatchStrategy::executeWrite() refuse anything else.
 *
 * It cannot be forged: the constructor is private and the proof is an HMAC over the confirmation id, the tool hash
 * and the payload digest with a random secret that exists only in the closures the service provider builds the manager,
 * gateway and strategy with (per application instance, never static, never configuration). Code that merely holds a
 * gateway or a strategy cannot mint one.
 */
final class ClaimedWrite
{
    /**
     * @param  array<string, mixed>  $payload
     */
    private function __construct(
        private ToolDefinition $tool,
        private array $payload,
        private string $confirmationId,
        private string $proof,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  Validated arguments.
     */
    public static function issue(string $secret, ToolDefinition $tool, array $payload, string $confirmationId): self
    {
        return new self($tool, $payload, $confirmationId, self::proofOf($secret, $tool, $payload, $confirmationId));
    }

    /**
     * Whether this claim was issued with $secret, for exactly this tool, payload and confirmation.
     */
    public function verifiedBy(string $secret): bool
    {
        // An instance built around the private constructor (reflection) has uninitialised properties: never verified.
        if ($secret === '' || ! isset($this->proof, $this->tool, $this->payload, $this->confirmationId)) {
            return false;
        }

        return hash_equals(self::proofOf($secret, $this->tool, $this->payload, $this->confirmationId), $this->proof);
    }

    public function tool(): ToolDefinition
    {
        return $this->tool;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }

    public function confirmationId(): string
    {
        return $this->confirmationId;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function proofOf(string $secret, ToolDefinition $tool, array $payload, string $confirmationId): string
    {
        return hash_hmac('sha256', $confirmationId.'|'.$tool->hash().'|'.hash('sha256', PendingConfirmation::canonicalJson($payload)), $secret);
    }
}
