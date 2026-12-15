<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

use MohamedFayez\AiAssistant\Review\Canonical;

/**
 * One proposed write, bound to the exact payload, tool, user, guard, tenant and
 * origin it was proposed for. Value object: the manager derives changed copies with
 * with(). `toPublicArray()` is the stable shape shown to the host UI; `toRecord()` /
 * `fromRecord()` are the internal cache format (`v: 1`, may change in a minor).
 */
final class PendingConfirmation
{
    public const RECORD_VERSION = 1;

    public const PENDING = 'pending';

    public const IN_FLIGHT = 'in_flight';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const INVALIDATED = 'invalidated';

    public const STATES = [self::PENDING, self::IN_FLIGHT, self::COMPLETED, self::CANCELLED, self::EXPIRED, self::INVALIDATED];

    public const PERFORMED = ['yes', 'no', 'unknown'];

    /**
     * @param  array<string, mixed>  $payload  Validated, type-normalised arguments.
     * @param  array{class: string, id: string}  $user
     * @param  list<array{name: string, value: mixed, description: string}>  $fields
     * @param  ?array<string, mixed>  $result  The redacted, capped ToolResult::toArray() once completed.
     */
    public function __construct(
        public string $id,
        public string $tool,
        public string $slug,
        public string $toolHash,
        public string $manifestHash,
        public string $method,
        public string $path,
        public array $payload,
        public array $user,
        public string $guard,
        public ?string $tenant,
        public string $origin,
        public ?string $chatId,
        public string $title,
        public string $summary,
        public array $fields,
        public int $createdAt,
        public int $expiresAt,
        public string $state = self::PENDING,
        public ?int $claimedAt = null,
        public ?int $finishedAt = null,
        public ?array $result = null,
        public ?string $performed = null,
        public bool $redacted = false,
        public ?string $storedSha256 = null,
        public ?string $payloadHmac = null,
    ) {}

    /**
     * The canonical JSON of the payload (keys sorted): what is bound, hashed and sent.
     */
    public function canonicalPayload(): string
    {
        return self::canonicalJson($this->payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function canonicalJson(array $payload): string
    {
        return $payload === [] ? '{}' : Canonical::json($payload);
    }

    public function payloadSha256(): string
    {
        return $this->storedSha256 ?? hash('sha256', $this->canonicalPayload());
    }

    /**
     * A copy without any payload or field VALUE (kept: the digests, field names, title, summary and the
     * redacted result). Every record that is no longer pending is stored like this, and a view of it never
     * has values again.
     */
    public function scrubbed(?string $payloadHmac): self
    {
        if ($this->redacted) {
            return $this;
        }

        return $this->with([
            'storedSha256' => $this->payloadSha256(),
            'payloadHmac' => $payloadHmac,
            'payload' => [],
            'fields' => array_map(static fn (array $f): array => ['name' => $f['name'], 'value' => null, 'description' => $f['description']], $this->fields),
            'redacted' => true,
        ]);
    }

    /**
     * The payload-free view handed to audit events.
     */
    public function toView(): ConfirmationView
    {
        return new ConfirmationView(
            $this->id, $this->state, $this->tool, $this->slug, $this->title, $this->summary, $this->method,
            array_column($this->fields, 'name'), $this->payloadSha256(), $this->user['id'], $this->guard, $this->tenant,
            $this->chatId, $this->createdAt, $this->expiresAt, $this->performed,
        );
    }

    /**
     * A copy with some properties replaced.
     *
     * @param  array<string, mixed>  $changes  property name => value
     */
    public function with(array $changes): self
    {
        $copy = clone $this;

        foreach ($changes as $name => $value) {
            if (! property_exists($copy, $name)) {
                throw new \InvalidArgumentException('Unknown property '.$name);
            }

            $copy->{$name} = $value;
        }

        return $copy;
    }

    public function isTerminal(): bool
    {
        return in_array($this->state, [self::COMPLETED, self::CANCELLED, self::EXPIRED, self::INVALIDATED], true);
    }

    /**
     * The stable shape for the host UI.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        $c = $this->state === self::PENDING ? $this : $this->scrubbed(null);
        $out = [
            'id' => $this->id,
            'state' => $this->state,
            'tool' => $this->tool,
            'title' => $this->title,
            'summary' => $this->summary,
            'method' => $this->method,
            'path' => $this->path,
            // An empty payload stays a JSON object.
            'payload' => $c->payload === [] ? new \stdClass : $c->payload,
            // Values are only ever present while the confirmation is pending.
            'fields' => $c->fields,
            'created_at' => self::iso($this->createdAt),
            'expires_at' => self::iso($this->expiresAt),
        ];

        if ($this->state === self::COMPLETED) {
            $out['performed'] = $this->performed;
            $out['result'] = $this->result;
        }

        return $out;
    }

    /**
     * The internal record (without `mac`). Only a pending record carries the payload and field values.
     *
     * @return array<string, mixed>
     */
    public function toRecord(): array
    {
        return [
            'v' => self::RECORD_VERSION,
            'id' => $this->id,
            'tool' => $this->tool,
            'slug' => $this->slug,
            'tool_hash' => $this->toolHash,
            'manifest_hash' => $this->manifestHash,
            'method' => $this->method,
            'path' => $this->path,
            'payload' => $this->payload,
            'payload_sha256' => $this->payloadSha256(),
            'user' => $this->user,
            'guard' => $this->guard,
            'tenant' => $this->tenant,
            'origin' => $this->origin,
            'chat_id' => $this->chatId,
            'title' => $this->title,
            'summary' => $this->summary,
            'fields' => $this->fields,
            'state' => $this->state,
            'created_at' => $this->createdAt,
            'expires_at' => $this->expiresAt,
            'claimed_at' => $this->claimedAt,
            'finished_at' => $this->finishedAt,
            'result' => $this->result,
            'performed' => $this->performed,
            'redacted' => $this->redacted,
            'payload_hmac' => $this->payloadHmac,
        ];
    }

    /**
     * Strict parse of a decoded record. null for anything malformed, including a
     * payload that no longer matches its recorded hash.
     *
     * @param  array<string, mixed>  $r
     */
    public static function fromRecord(array $r): ?self
    {
        $strings = ['id', 'tool', 'slug', 'tool_hash', 'manifest_hash', 'method', 'path', 'guard', 'origin', 'title', 'summary', 'state', 'payload_sha256'];

        foreach ($strings as $key) {
            if (! is_string($r[$key] ?? null)) {
                return null;
            }
        }

        if (($r['v'] ?? null) !== self::RECORD_VERSION || ! in_array($r['state'], self::STATES, true)
            || ! is_array($r['payload'] ?? null) || ! is_bool($r['redacted'] ?? false)
            || ($r['payload_hmac'] ?? null) !== null && ! is_string($r['payload_hmac']) || ! is_array($r['fields'] ?? null)
            || ! is_array($r['user'] ?? null) || ! is_string($r['user']['class'] ?? null) || ! is_string($r['user']['id'] ?? null)
            || ! is_int($r['created_at'] ?? null) || ! is_int($r['expires_at'] ?? null)
            || ! array_key_exists('tenant', $r) || ($r['tenant'] !== null && ! is_string($r['tenant']))
            || ($r['chat_id'] ?? null) !== null && ! is_string($r['chat_id'])
            || ($r['claimed_at'] ?? null) !== null && ! is_int($r['claimed_at'])
            || ($r['finished_at'] ?? null) !== null && ! is_int($r['finished_at'])
            || ($r['result'] ?? null) !== null && ! is_array($r['result'])
            || ($r['performed'] ?? null) !== null && ! in_array($r['performed'], self::PERFORMED, true)) {
            return null;
        }

        $fields = [];
        foreach ($r['fields'] as $f) {
            if (! is_array($f) || ! is_string($f['name'] ?? null) || ! array_key_exists('value', $f) || ! is_string($f['description'] ?? null)) {
                return null;
            }

            $fields[] = ['name' => $f['name'], 'value' => $f['value'], 'description' => $f['description']];
        }

        $redacted = ($r['redacted'] ?? false) === true;

        // A redacted record never carries values (and its digest cannot be recomputed); a pending one must match its digest.
        if ($redacted && ($r['payload'] !== [] || $r['state'] === self::PENDING)) {
            return null;
        }

        $c = new self(
            $r['id'], $r['tool'], $r['slug'], $r['tool_hash'], $r['manifest_hash'], $r['method'], $r['path'],
            $r['payload'], ['class' => $r['user']['class'], 'id' => $r['user']['id']], $r['guard'], $r['tenant'], $r['origin'],
            $r['chat_id'] ?? null, $r['title'], $r['summary'], $fields, $r['created_at'], $r['expires_at'], $r['state'],
            $r['claimed_at'] ?? null, $r['finished_at'] ?? null, $r['result'] ?? null, $r['performed'] ?? null,
            $redacted, $redacted ? $r['payload_sha256'] : null, $r['payload_hmac'] ?? null,
        );

        return $redacted || hash_equals($c->payloadSha256(), $r['payload_sha256']) ? $c : null;
    }

    public static function iso(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
