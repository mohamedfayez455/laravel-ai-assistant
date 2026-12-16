<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\StoreFailure;

/**
 * The counter store of budgets and rate limits: a Laravel cache store (ADR 0014 section 3). Resolved lazily, only when a
 * counter is used. Holds collaborators and config, no state.
 */
final class GuardrailStore
{
    public function __construct(private Factory $cache, private GuardrailConfig $config, private bool $testing = false) {}

    /**
     * Why counters cannot be kept in this store, or null when it is usable.
     */
    public function unusableReason(): ?string
    {
        try {
            $repository = $this->cache->store($this->config->storeName());
        } catch (\Throwable) {
            return 'the guardrail cache store cannot be resolved';
        }

        $store = method_exists($repository, 'getStore') ? $repository->getStore() : null;

        if ($store === null) {
            return 'the guardrail cache store cannot be inspected';
        }

        if ($store instanceof NullStore) {
            return 'the null cache store never keeps a counter';
        }

        if ($store instanceof ArrayStore && ! $this->testing) {
            return 'the array cache store is per process: limits would reset on every request';
        }

        return null;
    }

    /**
     * A caveat of a usable store, or null.
     */
    public function warning(): ?string
    {
        try {
            $repository = $this->cache->store($this->config->storeName());
            $store = method_exists($repository, 'getStore') ? $repository->getStore() : null;
        } catch (\Throwable) {
            return null;
        }

        return $store instanceof FileStore
            ? 'the file cache store only works on a single server: use redis, memcached, database or dynamodb in production'
            : null;
    }

    /**
     * Create-if-missing with a TTL, then increment, retrying once when the key vanished in between.
     *
     * @throws StoreFailure
     */
    public function increment(string $key, int $amount, int $ttl): int
    {
        return $this->locked($key, function () use ($key, $amount, $ttl): int {
            $repository = $this->repository();

            // Atomic create-if-missing with a TTL; the result is irrelevant. (Redis INCRBY alone would create a key without TTL,
            // Memcached and Database return false when incrementing a missing key.)
            $repository->add($key, 0, max(1, $ttl));
            $n = $repository->increment($key, $amount);

            if ($n === false) {
                $repository->add($key, 0, max(1, $ttl));
                $n = $repository->increment($key, $amount);
            }

            if (! is_int($n)) {
                throw new StoreFailure('The guardrail cache store did not return a counter.');
            }

            return $n;
        });
    }

    /**
     * Refund. A store that clamps at zero (Memcached) can only under-count, which is harmless. A key that vanished
     * (eviction, a reset during a chat) must not become a negative counter without a TTL: it is put back as 0 with the TTL.
     *
     * @throws StoreFailure
     */
    public function decrement(string $key, int $amount, int $ttl): void
    {
        $this->locked($key, function () use ($key, $amount, $ttl): void {
            $repository = $this->repository();
            $n = $repository->decrement($key, $amount);

            if ($n === false || (is_numeric($n) && $n < 0)) {
                $repository->put($key, 0, max(1, $ttl));
            }
        });
    }

    /**
     * @throws StoreFailure
     */
    public function get(string $key): int
    {
        try {
            $value = $this->repository()->get($key, 0);
        } catch (\Throwable $e) {
            throw new StoreFailure('The guardrail cache store failed.', 0, $e);
        }

        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    /**
     * @throws StoreFailure
     */
    public function forget(string $key): void
    {
        try {
            $this->repository()->forget($key);
        } catch (\Throwable $e) {
            throw new StoreFailure('The guardrail cache store failed.', 0, $e);
        }
    }

    /**
     * A rate limiter over this store (only hit(), availableIn() and clear() are used, present in Laravel 8 to 13).
     *
     * @throws StoreFailure
     */
    public function rateLimiter(): RateLimiter
    {
        try {
            return new RateLimiter($this->repository());
        } catch (\Throwable $e) {
            throw new StoreFailure('The guardrail cache store cannot be resolved.', 0, $e);
        }
    }

    /**
     * Run $work; on a FileStore (whose increment is read-modify-write) under a store lock when it can lock.
     *
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     *
     * @throws StoreFailure
     */
    private function locked(string $key, \Closure $work)
    {
        try {
            $store = $this->repository()->getStore();

            if ($store instanceof FileStore && interface_exists(LockProvider::class) && $store instanceof LockProvider) {
                return $store->lock($key.':lock', 10)->block(5, $work);
            }

            return $work();
        } catch (StoreFailure $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new StoreFailure('The guardrail cache store failed.', 0, $e);
        }
    }

    /**
     * @return Repository
     */
    private function repository()
    {
        return $this->cache->store($this->config->storeName());
    }
}
