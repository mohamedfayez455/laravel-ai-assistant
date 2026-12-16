<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;

/**
 * The guardrail factory the Orchestrator holds (ADR 0014). Collaborators and config only; every chat() call gets its
 * own ChatGuard.
 */
final class Guardrails
{
    public function __construct(
        private GuardrailConfig $config,
        private GuardrailStore $store,
        private BudgetLedger $ledger,
        private RateGuard $rates,
        private DayClock $clock,
        private TokenCounter $counter,
        private AuditLogger $audit,
    ) {}

    /**
     * The master switch (`guardrails.enabled`). Off: start() returns null and the chat is exactly as in 1.5.
     */
    public function enabled(): bool
    {
        return $this->config->enabled();
    }

    /**
     * Begin the guardrails of one chat: store usability, tenant, chats per minute and a fast refusal when a scope is
     * already exhausted. The refusal, if any, is on the returned guard. Null when the guardrails are switched off.
     */
    public function start(AuthContext $ctx, string $chatId): ?ChatGuard
    {
        if (! $this->config->enabled()) {
            return null;
        }

        return (new ChatGuard(
            $ctx,
            $chatId,
            $this->config,
            $this->store,
            $this->ledger,
            $this->rates,
            $this->clock,
            $this->counter,
            $this->audit,
            new LoopGuard($this->config->maxIdenticalToolCalls(), $this->config->maxConsecutiveToolErrors()),
        ))->begin();
    }
}
