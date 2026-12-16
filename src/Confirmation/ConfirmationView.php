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
     * @param  ?array{model: string, param: string, key: ?string}  $target  Destructive only. With destructive.log_target_key off the key is null, the
     *                                                                      summary has no key or label, `payloadSha256` is '' and `payloadHmac` (a keyed digest) is
     *                                                                      shown in its place: a bare sha256 of a payload that is just the key could be brute-forced.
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
        public string $kind = PendingConfirmation::KIND_WRITE,
        public ?array $target = null,
        public ?string $payloadHmac = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [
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

        // Destructive confirmations only, so the view of a write is exactly the 1.6 one.
        if ($this->kind === PendingConfirmation::KIND_DESTRUCTIVE) {
            $out['kind'] = $this->kind;
            $out['target'] = $this->target;

            if ($this->target !== null && $this->target['key'] === null) {
                unset($out['payload_sha256']);

                if ($this->payloadHmac !== null) {
                    $out['payload_hmac'] = $this->payloadHmac;
                }
            }
        }

        return $out;
    }
}
