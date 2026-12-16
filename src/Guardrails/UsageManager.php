<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

use Illuminate\Contracts\Auth\Authenticatable;
use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\StoreFailure;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\TenantUnresolved;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;

/**
 * Read and reset today's token usage per scope (ADR 0014 section 9). A trusted host API behind `AiAssistant::usage()`
 * and `ai:usage`; there is no HTTP endpoint. Holds collaborators only, no state.
 */
final class UsageManager
{
    public function __construct(
        private BudgetLedger $ledger,
        private GuardrailStore $store,
        private GuardrailConfig $config,
        private DayClock $clock,
        private AuditLogger $audit,
    ) {}

    /**
     * Today's usage of a user and of the tenant and global scopes that apply to them.
     *
     * @param  Authenticatable|AuthContext|null  $who  null = the current default guard's user
     *
     * @throws StoreFailure when the counter store is unusable
     * @throws TenantUnresolved when a tenant budget is on and the tenant cannot be resolved
     */
    public function forUser(Authenticatable|AuthContext|null $who = null): UsageReport
    {
        $ctx = $this->context($who);
        $user = $this->usage($this->userScope($ctx->user()));
        $tenant = null;
        $global = null;

        foreach ($this->ledger->scopesFor($ctx) as $scope) {
            if ($scope->kind === UsageScope::TENANT) {
                $tenant = $this->usage($scope);
            } elseif ($scope->kind === UsageScope::GLOBAL) {
                $global = $this->usage($scope);
            }
        }

        $effective = PHP_INT_MAX;
        foreach ([$user, $tenant, $global] as $usage) {
            if ($usage !== null && $usage->remaining !== null) {
                $effective = min($effective, $usage->remaining);
            }
        }

        return new UsageReport($user, $tenant, $global, $effective);
    }

    /**
     * @throws \InvalidArgumentException for an invalid tenant key
     * @throws StoreFailure
     */
    public function forTenant(string $tenantKey): ScopeUsage
    {
        return $this->usage($this->tenantScope($tenantKey));
    }

    /**
     * @throws StoreFailure
     */
    public function global(): ScopeUsage
    {
        return $this->usage($this->globalScope());
    }

    /**
     * Forget today's counter of a user. Returns the state after the reset. Audited as `usage_reset`.
     *
     * @param  string  $via  `php` or `console` (audit only)
     *
     * @throws StoreFailure
     */
    public function resetUser(Authenticatable $user, string $via = 'php'): ScopeUsage
    {
        return $this->reset($this->userScope($user), (string) $this->identifier($user), $via);
    }

    /**
     * @throws \InvalidArgumentException for an invalid tenant key
     * @throws StoreFailure
     */
    public function resetTenant(string $tenantKey, string $via = 'php'): ScopeUsage
    {
        return $this->reset($this->tenantScope($tenantKey), $tenantKey, $via);
    }

    /**
     * @throws StoreFailure
     */
    public function resetGlobal(string $via = 'php'): ScopeUsage
    {
        return $this->reset($this->globalScope(), null, $via);
    }

    private function reset(UsageScope $scope, ?string $subject, string $via): ScopeUsage
    {
        $previous = 0;

        if ($this->config->storeBacked()) {
            $this->ready();
            $previous = $this->ledger->reset($scope);
        }

        $this->audit->usageReset([
            'scope' => $scope->kind,
            'subject' => $subject,
            'day' => $this->clock->today(),
            'previous_used' => $previous,
            'via' => $via,
        ]);

        return $this->usage($scope);
    }

    private function usage(UsageScope $scope): ScopeUsage
    {
        $used = 0;
        $micros = 0;
        $day = $this->clock->today();

        if ($this->config->storeBacked()) {
            $this->ready();
            $used = $this->ledger->used($scope, $day);
            $micros = $this->config->hasPricing() ? $this->ledger->cost($scope, $day) : 0;
        }

        $limited = $scope->limit > 0;
        $pricing = $this->config->hasPricing();

        return new ScopeUsage(
            $scope->kind,
            $day,
            $this->clock->timezone(),
            $used,
            $scope->limit,
            $limited ? max(0, $scope->limit - $used) : null,
            $limited && $used >= $scope->limit,
            $this->clock->resetsAt()->toIso8601String(),
            $pricing ? $micros / 1e6 : null,
            $pricing ? $this->config->currency() : null,
        );
    }

    /**
     * @throws StoreFailure
     */
    private function ready(): void
    {
        $reason = $this->store->unusableReason();

        if ($reason !== null) {
            throw new StoreFailure('The usage counters are not available: '.$reason.'.');
        }
    }

    private function userScope(Authenticatable $user): UsageScope
    {
        return new UsageScope(UsageScope::USER, UsageScope::userHash($user), $this->config->perUserDaily(), $this->config->prefix());
    }

    private function tenantScope(string $tenantKey): UsageScope
    {
        TenantKey::validate($tenantKey);

        return new UsageScope(UsageScope::TENANT, UsageScope::tenantHash($tenantKey), $this->config->perTenantDaily(), $this->config->prefix(), $tenantKey);
    }

    private function globalScope(): UsageScope
    {
        return new UsageScope(UsageScope::GLOBAL, 'global', $this->config->globalDaily(), $this->config->prefix());
    }

    private function context(Authenticatable|AuthContext|null $who): AuthContext
    {
        if ($who instanceof AuthContext) {
            return $who;
        }

        return $who instanceof Authenticatable ? GuardAuthContext::for($who, null) : GuardAuthContext::current();
    }

    private function identifier(Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : '';
    }
}
