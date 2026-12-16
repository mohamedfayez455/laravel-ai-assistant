<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;

/**
 * Where pending confirmations live: the Laravel cache (a configurable store name),
 * as MAC'd JSON strings ENCRYPTED at rest (AES-256-GCM, id as AAD; never PHP serialize, so nothing is ever
 * revived from the cache), with the cache's native TTL and its atomic locks. It holds only
 * collaborators and config; no state.
 *
 * A store is `usable()` only if it can keep a record and hand out REAL locks:
 * not the null store, the array store only under `testing`, and it must be a
 * LockProvider.
 */
final class ConfirmationStore
{
    private const INDEX_KIND = 'owner_index';

    /**
     * @param  array<string, mixed>  $config  The `ai-assistant.confirmations` config.
     */
    public function __construct(private Factory $cache, private ConfirmationSigner $signer, private array $config, private bool $testing = false) {}

    public static function validId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{32}$/D', $id) === 1;
    }

    public function key(string $id): string
    {
        return $this->prefix().$id;
    }

    /**
     * Why writes cannot be confirmed with this store, or null when it is usable.
     */
    public function unusableReason(): ?string
    {
        if (! $this->signer->available()) {
            return 'app.key is empty, so confirmation records cannot be signed';
        }

        if (! $this->signer->canEncrypt()) {
            return 'openssl with aes-256-gcm is unavailable, so confirmation records cannot be encrypted';
        }

        try {
            $repository = $this->cache->store($this->storeName());
        } catch (\Throwable $e) {
            return 'the confirmation cache store cannot be resolved';
        }

        $store = method_exists($repository, 'getStore') ? $repository->getStore() : null;

        if ($store === null) {
            return 'the confirmation cache store cannot be inspected';
        }

        if ($store instanceof NullStore) {
            return 'the null cache store never keeps a confirmation';
        }

        if ($store instanceof ArrayStore && ! $this->testing) {
            return 'the array cache store is per process: confirmations would vanish between requests and locks would not be shared';
        }

        if (! interface_exists(LockProvider::class) || ! $store instanceof LockProvider) {
            return 'the cache store does not support atomic locks';
        }

        return null;
    }

    public function usable(): bool
    {
        return $this->unusableReason() === null;
    }

    /**
     * A caveat of a usable store, or null.
     */
    public function warning(): ?string
    {
        try {
            $store = $this->cache->store($this->storeName());
            $store = method_exists($store, 'getStore') ? $store->getStore() : null;
        } catch (\Throwable) {
            return null;
        }

        return $store instanceof FileStore
            ? 'the file cache store only works on a single server: use redis, memcached, database or dynamodb in production'
            : null;
    }

    /**
     * The record of $id, or null when there is none or it cannot be trusted (does not decrypt, not valid JSON, a
     * wrong MAC, an id that differs from its key, a malformed shape). $tampered tells the two apart.
     */
    public function read(string $id, ?bool &$tampered = null): ?PendingConfirmation
    {
        $tampered = false;

        if (! self::validId($id)) {
            return null;
        }

        $raw = $this->repository()->get($this->key($id));

        if ($raw === null) {
            return null;
        }

        // Fails closed: anything that does not decrypt under THIS app.key and THIS id is not a record.
        $plain = is_string($raw) ? $this->signer->decrypt($raw, $id) : null;
        $record = $plain !== null ? json_decode($plain, true) : null;
        $confirmation = is_array($record) && $this->signer->verify($record) ? PendingConfirmation::fromRecord($record) : null;

        if ($confirmation === null || $confirmation->id !== $id) {
            $tampered = true;

            return null;
        }

        return $confirmation;
    }

    /**
     * @param  int  $ttl  Seconds the cache keeps it (at least 1).
     */
    public function write(PendingConfirmation $confirmation, int $ttl): bool
    {
        try {
            // Only a pending record keeps the user's values; every later state keeps digests and names only.
            if ($confirmation->state !== PendingConfirmation::PENDING) {
                $confirmation = $confirmation->scrubbed($this->signer->payloadHmac($confirmation->canonicalPayload()));
            }

            $blob = $this->signer->encrypt($this->encode($confirmation->toRecord()), $confirmation->id);

            return $blob !== null && (bool) $this->repository()->put($this->key($confirmation->id), $blob, max(1, $ttl));
        } catch (\Throwable) {
            return false;
        }
    }

    public function forget(string $id): void
    {
        $this->repository()->forget($this->key($id));
    }

    /**
     * The lock that guards the pending to in_flight compare-and-set of one confirmation.
     */
    public function lock(string $id): Lock
    {
        return $this->lockNamed($this->key($id).':lock', (int) ($this->config['lock_seconds'] ?? 10));
    }

    /**
     * Index key of one owner: sha256 of the user class, id, guard and tenant.
     */
    public function ownerKey(string $userClass, string $userId, string $guard, ?string $tenant): string
    {
        return hash('sha256', $userClass.'|'.$userId.'|'.$guard.'|'.($tenant ?? ''));
    }

    /**
     * The (verified) entries of an owner's index: pending confirmations still inside their TTL.
     * An index that fails its MAC reads as empty.
     *
     * @return list<array{id: string, expires_at: int}>
     */
    public function indexEntries(string $ownerKey): array
    {
        $raw = $this->repository()->get($this->indexKey($ownerKey));
        $data = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($data) || ($data['kind'] ?? null) !== self::INDEX_KIND || ! $this->signer->verify($data) || ! is_array($data['entries'] ?? null)) {
            return [];
        }

        $out = [];
        foreach ($data['entries'] as $e) {
            if (is_array($e) && is_string($e['id'] ?? null) && self::validId($e['id']) && is_int($e['expires_at'] ?? null)) {
                $out[] = ['id' => $e['id'], 'expires_at' => $e['expires_at']];
            }
        }

        return $out;
    }

    /**
     * Read-modify-write of an owner's index under its own lock. Returns false (nothing written)
     * when the lock cannot be taken or the write fails.
     *
     * @param  callable(list<array{id: string, expires_at: int}>): list<array{id: string, expires_at: int}>  $mutate
     */
    public function updateIndex(string $ownerKey, callable $mutate): bool
    {
        try {
            $lock = $this->lockNamed($this->indexKey($ownerKey).':lock', (int) ($this->config['lock_seconds'] ?? 10));

            // A few concurrent proposals of one user must queue briefly, not fail.
            $lock->block(1);
        } catch (\Throwable) {
            return false;
        }

        try {
            $entries = array_values($mutate($this->indexEntries($ownerKey)));

            return (bool) $this->repository()->put($this->indexKey($ownerKey), $this->encode([
                'kind' => self::INDEX_KIND,
                'v' => PendingConfirmation::RECORD_VERSION,
                'entries' => $entries,
            ]), max(1, (int) ($this->config['ttl'] ?? 600) + (int) ($this->config['retain'] ?? 86400)));
        } catch (\Throwable) {
            return false;
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
            }
        }
    }

    // ------------------------------------------------- destructive tier (ADR 0015)

    /**
     * Counts one destructive confirm of an owner in the current window and returns the hits so far (the caller refuses
     * above its limit). Uses Laravel's RateLimiter on the confirmation store.
     *
     * @throws \Throwable when the store fails: the caller refuses (fail closed)
     */
    public function hitDestructiveRate(string $ownerKey, int $windowSeconds): int
    {
        return (int) (new RateLimiter($this->repository()))->hit($this->prefix().'d:rate:'.$ownerKey, max(1, $windowSeconds));
    }

    /**
     * Stores a marker forever (a suspension): no TTL, so only a deliberate clear removes it.
     */
    public function putMarker(string $name, string $value): bool
    {
        try {
            return (bool) $this->repository()->forever($this->prefix().$name, $value);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @throws \Throwable when the store fails: the caller treats an unreadable marker as present (fail closed)
     */
    public function hasMarker(string $name): bool
    {
        return $this->repository()->get($this->prefix().$name) !== null;
    }

    public function forgetMarker(string $name): bool
    {
        try {
            return (bool) $this->repository()->forget($this->prefix().$name);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $record  Without `mac`.
     */
    private function encode(array $record): string
    {
        return (string) json_encode($this->signer->seal($record), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function indexKey(string $ownerKey): string
    {
        return $this->prefix().'owner:'.$ownerKey;
    }

    private function lockNamed(string $name, int $seconds): Lock
    {
        $store = $this->repository()->getStore();

        if (! interface_exists(LockProvider::class) || ! $store instanceof LockProvider) {
            throw new \RuntimeException('The confirmation cache store does not support locks.');
        }

        return $store->lock($name, max(1, $seconds));
    }

    /**
     * @return Repository
     */
    private function repository()
    {
        return $this->cache->store($this->storeName());
    }

    private function storeName(): ?string
    {
        $name = $this->config['store'] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function prefix(): string
    {
        $prefix = $this->config['prefix'] ?? 'ai-assistant:confirmation:';

        return is_string($prefix) && $prefix !== '' ? $prefix : 'ai-assistant:confirmation:';
    }
}
