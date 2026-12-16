<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

/**
 * The scopes that apply to one user today: the user's own, its tenant (when tenant budgets are on and the resolver
 * returns a key) and the global one (when configured).
 */
final class UsageReport
{
    /**
     * @param  int  $effectiveRemaining  the smallest remaining over the limited scopes; PHP_INT_MAX when none is limited
     */
    public function __construct(
        public ScopeUsage $user,
        public ?ScopeUsage $tenant,
        public ?ScopeUsage $global,
        public int $effectiveRemaining,
    ) {}

    /**
     * @return array{user: array<string, mixed>, tenant: ?array<string, mixed>, global: ?array<string, mixed>, effective_remaining: int}
     */
    public function toArray(): array
    {
        return [
            'user' => $this->user->toArray(),
            'tenant' => $this->tenant?->toArray(),
            'global' => $this->global?->toArray(),
            'effective_remaining' => $this->effectiveRemaining,
        ];
    }
}
