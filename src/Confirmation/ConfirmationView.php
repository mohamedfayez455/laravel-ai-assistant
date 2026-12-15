<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

/**
 * What audit events carry about a confirmation: everything EXCEPT the payload, the field values and the concrete path (path parameters are payload values): only the
 * route method, the field names and the payload's sha256). A host that really needs the values has them from the PHP return of
 * `propose()` or the show endpoint while the confirmation is pending, never from an event or from the cache.
 */
final class ConfirmationView
{
    /**
     * @param  list<string>  $fieldNames
     */
    public function __construct(
        public string $id,
        public string $state,
        public string $tool,
        public string $slug,
        public string $title,
        public string $summary,
        public string $method,
        public array $fieldNames,
        public string $payloadSha256,
        public string $userId,
        public string $guard,
        public ?string $tenant,
        public ?string $chatId,
        public int $createdAt,
        public int $expiresAt,
        public ?string $performed,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'state' => $this->state,
            'tool' => $this->tool,
            'slug' => $this->slug,
            'title' => $this->title,
            'summary' => $this->summary,
            'method' => $this->method,
            'field_names' => $this->fieldNames,
            'payload_sha256' => $this->payloadSha256,
            'user_id' => $this->userId,
            'guard' => $this->guard,
            'tenant' => $this->tenant,
            'chat_id' => $this->chatId,
            'created_at' => PendingConfirmation::iso($this->createdAt),
            'expires_at' => PendingConfirmation::iso($this->expiresAt),
            'performed' => $this->performed,
        ];
    }
}
