<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\BudgetRefused;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\StoreFailure;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\TenantUnresolved;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;

/**
 * Daily token counters per scope with reserve-before-send, commit-after (ADR 0014 section 4). Atomic increments only:
 * no lock, no check-then-act window. Holds collaborators; no state.
 */
final class BudgetLedger
{
    public function __construct(
        private GuardrailStore $store,
        private GuardrailConfig $config,
        private DayClock $clock,
        private TenantResolver $tenants,
    ) {}

    /**
     * The scopes that apply to this context, in the order user, tenant, global. The tenant resolver is only called when
     * a tenant budget is configured.
     *
     * @return list<UsageScope>
     *
     * @throws TenantUnresolved
     */
    public function scopesFor(AuthContext $ctx): array
    {
        $prefix = $this->config->prefix();
        $scopes = [];

        if ($this->config->perUserDaily() > 0) {
            $scopes[] = new UsageScope(UsageScope::USER, UsageScope::userHash($ctx->user()), $this->config->perUserDaily(), $prefix);
        }

        if ($this->config->perTenantDaily() > 0) {
            $key = $this->tenant($ctx);

            if ($key !== null) {
                $scopes[] = new UsageScope(UsageScope::TENANT, UsageScope::tenantHash($key), $this->config->perTenantDaily(), $prefix, $key);
            }
        }

        if ($this->config->globalDaily() > 0) {
            $scopes[] = new UsageScope(UsageScope::GLOBAL, 'global', $this->config->globalDaily(), $prefix);
        }

        return $scopes;
    }

    /**
     * Reserve $amount on every scope or none.
     *
     * @param  list<UsageScope>  $scopes
     *
     * @throws BudgetRefused the first scope that would go over its limit (the others are rolled back)
     * @throws StoreFailure
     */
    public function reserve(array $scopes, int $amount): Reservation
    {
        $day = $this->clock->today();
        $ttl = $this->clock->ttl();
        $done = [];

        try {
            foreach ($scopes as $scope) {
                $key = $scope->counterKey($day);
                $n = $this->store->increment($key, $amount, $ttl);

                if ($scope->limit > 0 && $n > $scope->limit) {
                    $this->store->decrement($key, $amount, $ttl);

                    throw new BudgetRefused($scope);
                }

                $done[] = $scope;
            }
        } catch (\Throwable $e) {
            foreach ($done as $scope) {
                try {
                    $this->store->decrement($scope->counterKey($day), $amount, $ttl);
                } catch (StoreFailure) {
                    // Best effort: a counter that stays high only makes the next reservation more cautious.
                }
            }

            throw $e;
        }

        return new Reservation($scopes, $amount, $day, $ttl);
    }

    /**
     * Replace the reservation by what the call actually used. Every scope is attempted.
     *
     * @throws StoreFailure after trying all scopes, when at least one failed
     */
    public function commit(Reservation $reservation, int $counted, int $costMicros = 0): void
    {
        $delta = $counted - $reservation->amount;
        $failure = null;

        foreach ($reservation->scopes as $scope) {
            try {
                $key = $scope->counterKey($reservation->day);

                if ($delta > 0) {
                    $this->store->increment($key, $delta, $reservation->ttl);
                } elseif ($delta < 0) {
                    $this->store->decrement($key, -$delta, $reservation->ttl);
                }

                if ($costMicros > 0) {
                    $this->store->increment($scope->costKey($reservation->day), $costMicros, $reservation->ttl);
                }
            } catch (StoreFailure $e) {
                $failure = $failure ?? $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * The call failed before anything was billed: give the whole reservation back.
     *
     * @throws StoreFailure after trying all scopes, when at least one failed
     */
    public function release(Reservation $reservation): void
    {
        $failure = null;

        foreach ($reservation->scopes as $scope) {
            try {
                $this->store->decrement($scope->counterKey($reservation->day), $reservation->amount, $reservation->ttl);
            } catch (StoreFailure $e) {
                $failure = $failure ?? $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Advisory peek: the first scope that could not take $amount more, or null.
     *
     * @param  list<UsageScope>  $scopes
     *
     * @throws StoreFailure
     */
    public function canAfford(array $scopes, int $amount): ?UsageScope
    {
        foreach ($scopes as $scope) {
            if ($scope->limit > 0 && $this->used($scope) + $amount > $scope->limit) {
                return $scope;
            }
        }

        return null;
    }

    /**
     * The first scope already at or over its limit, or null.
     *
     * @param  list<UsageScope>  $scopes
     *
     * @throws StoreFailure
     */
    public function exhausted(array $scopes): ?UsageScope
    {
        foreach ($scopes as $scope) {
            if ($scope->limit > 0 && $this->used($scope) >= $scope->limit) {
                return $scope;
            }
        }

        return null;
    }

    /**
     * @throws StoreFailure
     */
    public function used(UsageScope $scope, ?string $day = null): int
    {
        return $this->store->get($scope->counterKey($day ?? $this->clock->today()));
    }

    /**
     * The display cost counter of a scope in micro-units (0 when pricing was never configured).
     *
     * @throws StoreFailure
     */
    public function cost(UsageScope $scope, ?string $day = null): int
    {
        return $this->store->get($scope->costKey($day ?? $this->clock->today()));
    }

    /**
     * Forget today's counter (and cost counter) of a scope. Returns what it held.
     *
     * @throws StoreFailure
     */
    public function reset(UsageScope $scope): int
    {
        $day = $this->clock->today();
        $previous = $this->used($scope, $day);
        $this->store->forget($scope->counterKey($day));
        $this->store->forget($scope->costKey($day));

        return $previous;
    }

    /**
     * @throws TenantUnresolved
     */
    private function tenant(AuthContext $ctx): ?string
    {
        try {
            $key = $this->tenants->resolve($ctx);
        } catch (\Throwable $e) {
            throw new TenantUnresolved('The tenant could not be resolved.', 0, $e);
        }

        if ($key === null) {
            return null;
        }

        if (! TenantKey::isValid($key)) {
            throw new TenantUnresolved('The tenant key is invalid.');
        }

        return $key;
    }
}
