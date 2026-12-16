<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\ToolResult;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\BudgetRefused;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\StoreFailure;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\TenantUnresolved;
use MohamedFayez\AiAssistant\Llm\LlmRequest;
use MohamedFayez\AiAssistant\Llm\LlmResponse;

/**
 * The guardrails of ONE chat() call, used by the Orchestrator (ADR 0014 sections 4 to 7): reserve before a model call,
 * commit after, refuse tools, record usage. One instance per run; it never alters a request, it only decides whether
 * one is sent. A refusal is an array `{stop: string, guardrail: {status, scope, retry_after, before_model}}`.
 */
final class ChatGuard
{
    public const TOOL_MESSAGES = [
        LoopGuard::REPEATED_CALL => 'You already called this tool with these arguments; use the earlier result.',
        LoopGuard::TOOL_FAILING => 'This tool keeps failing; do not call it again in this conversation.',
        'tool_rate_limited' => 'Too many tool calls in a short time; try again later.',
        'budget_exceeded' => 'The daily usage limit has been reached.',
        'guardrails_unavailable' => 'The usage limits cannot be checked right now.',
    ];

    private bool $metered = true;

    private bool $storeTripped = false;

    /** @var array{stop: string, guardrail: array<string, mixed>}|null */
    private ?array $refusal = null;

    /** @var list<UsageScope> */
    private array $scopes = [];

    private ?Reservation $reservation = null;

    private int $calls = 0;

    /** @var array{input: int, output: int, cache_creation: int, cache_read: int} */
    private array $tokens = ['input' => 0, 'output' => 0, 'cache_creation' => 0, 'cache_read' => 0];

    private int $counted = 0;

    private int $costMicros = 0;

    /** @var array<string, mixed>|null */
    private ?array $previousUsage = null;

    private ?string $tenant = null;

    private string $day;

    public function __construct(
        private AuthContext $ctx,
        private string $chatId,
        private GuardrailConfig $config,
        private GuardrailStore $store,
        private BudgetLedger $ledger,
        private RateGuard $rates,
        private DayClock $clock,
        private TokenCounter $counter,
        private AuditLogger $audit,
        private LoopGuard $loop,
    ) {
        $this->day = $clock->today();
    }

    /**
     * Run the checks that come before the first model call. Called once by Guardrails::start().
     */
    public function begin(): self
    {
        // Nothing store-backed is on: the cache is never touched.
        if (! $this->config->storeBacked()) {
            return $this;
        }

        // A user without a usable identifier would share one bucket with every such user: refuse, whatever on_store_failure says.
        if (! UsageScope::identified($this->ctx->user())) {
            $this->trip('identity', 'user_unidentified');
            $this->error('the authenticated user has no usable auth identifier (getAuthIdentifier() returned null, an array or an empty value), so no per-user limit can be kept. Fix the user model\'s getAuthIdentifier(), or set AI_ASSISTANT_GUARDRAILS=false to run without guardrails.');
            $this->refusal = $this->stop('guardrails_unavailable', null, null);

            return $this;
        }

        $reason = $this->store->unusableReason();
        if ($reason !== null) {
            $this->refusal = $this->storeFailed($reason);

            return $this;
        }

        try {
            $this->scopes = $this->ledger->scopesFor($this->ctx);
        } catch (TenantUnresolved) {
            $this->trip('tenant', 'tenant_unresolved');
            $this->refusal = $this->stop('tenant_unresolved', null, null);

            return $this;
        }

        foreach ($this->scopes as $scope) {
            $this->tenant = $scope->tenantKey ?? $this->tenant;
        }

        try {
            if ($this->config->chatsPerMinute() > 0) {
                $retry = $this->rates->hitChat($this->ctx);

                if ($retry !== null) {
                    $this->trip('rate_limit', 'chats_per_minute');
                    $this->refusal = $this->stop('rate_limited', 'user', $retry);

                    return $this;
                }
            }

            $exhausted = $this->ledger->exhausted($this->scopes);
            if ($exhausted !== null) {
                $this->refusal = $this->budgetStop($exhausted);
            }
        } catch (StoreFailure $e) {
            $this->refusal = $this->storeFailed($e->getMessage());
        }

        return $this;
    }

    /**
     * Why the chat must not start, or null.
     *
     * @return array{stop: string, guardrail: array<string, mixed>}|null
     */
    public function refusal(): ?array
    {
        return $this->refusal;
    }

    /**
     * Reserve the worst case of this call on every scope. A refusal means: do not send.
     *
     * @return array{stop: string, guardrail: array<string, mixed>}|null
     */
    public function beforeCall(LlmRequest $request): ?array
    {
        $this->reservation = null;

        if (! $this->metered || $this->scopes === []) {
            return null;
        }

        $amount = $this->estimate($request) + max(0, $request->maxTokens);

        try {
            $this->reservation = $this->ledger->reserve($this->scopes, $amount);
        } catch (BudgetRefused $e) {
            return $this->budgetStop($e->scope);
        } catch (StoreFailure $e) {
            return $this->storeFailed($e->getMessage());
        }

        return null;
    }

    /**
     * The model answered: charge what it used (the reservation when it reported no usage).
     */
    public function afterCall(LlmResponse $response): void
    {
        $this->calls++;
        $this->previousUsage = $response->usage;

        foreach ($this->counter->tokens($response->usage) as $type => $n) {
            $this->tokens[$type] += $n;
        }

        $counted = $this->counter->hasUsage($response->usage)
            ? $this->counter->counted($response->usage)
            : ($this->reservation !== null ? $this->reservation->amount : 0);
        $cost = $this->counter->costMicros($response->usage);
        $this->counted += $counted;
        $this->costMicros += $cost;

        if ($this->reservation !== null) {
            try {
                $this->ledger->commit($this->reservation, $counted, $cost);
            } catch (StoreFailure $e) {
                // Tokens are spent either way; the next reservation decides.
                $this->warn('commit failed: '.$e->getMessage());
            }
            $this->reservation = null;
        }
    }

    /**
     * The model call failed: give the reservation back.
     */
    public function afterError(): void
    {
        if ($this->reservation === null) {
            return;
        }

        try {
            $this->ledger->release($this->reservation);
        } catch (StoreFailure $e) {
            $this->warn('release failed: '.$e->getMessage());
        }

        $this->reservation = null;
    }

    /**
     * Could the next model call still be reserved? Checked before the tools of a response run, so no tool runs whose
     * result could never be read.
     *
     * @return array{stop: string, guardrail: array<string, mixed>}|null
     */
    public function canContinue(LlmRequest $next): ?array
    {
        if (! $this->metered || $this->scopes === []) {
            return null;
        }

        try {
            $scope = $this->ledger->canAfford($this->scopes, $this->estimate($next) + max(0, $next->maxTokens));
        } catch (StoreFailure $e) {
            return $this->storeFailed($e->getMessage());
        }

        return $scope !== null ? $this->budgetStop($scope) : null;
    }

    /**
     * Loop and rate checks for a tool call that is about to run. Null = run it. Otherwise the call is refused with
     * `status`/`message` (an error result for the model); `stop` is set when the chat must end after this batch.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: string, message: string, stop: ?string, guardrail: ?array<string, mixed>}|null
     */
    public function beforeTool(string $name, array $input, string $label): ?array
    {
        $reason = $this->loop->check($name, $input);

        if ($reason !== null) {
            $this->trip('loop', $reason, null, $label);
            $stop = null;

            if ($this->loop->refusals() >= 2) {
                $this->trip('loop', 'loop_detected', null, $label);
                $stop = $this->stop('loop_detected', null, null);
            }

            return ['status' => $reason, 'message' => self::TOOL_MESSAGES[$reason], 'stop' => $stop['stop'] ?? null, 'guardrail' => $stop['guardrail'] ?? null];
        }

        if (! $this->metered || $this->config->toolCallsPerMinute() <= 0) {
            return null;
        }

        try {
            $retry = $this->rates->hitTool($this->ctx);
        } catch (StoreFailure $e) {
            $refusal = $this->storeFailed($e->getMessage());

            return $refusal === null ? null : ['status' => 'guardrails_unavailable', 'message' => self::TOOL_MESSAGES['guardrails_unavailable'], 'stop' => $refusal['stop'], 'guardrail' => $refusal['guardrail']];
        }

        if ($retry === null) {
            return null;
        }

        $this->trip('rate_limit', 'tool_calls_per_minute', null, $label);
        $stop = $this->stop('rate_limited', 'user', $retry);

        return ['status' => 'tool_rate_limited', 'message' => self::TOOL_MESSAGES['tool_rate_limited'], 'stop' => $stop['stop'], 'guardrail' => $stop['guardrail']];
    }

    /**
     * The outcome of a tool call that ran.
     */
    public function afterTool(string $name, ToolResult $result): void
    {
        $this->loop->record($name, $result);
    }

    /**
     * One usage_recorded record for a chat that sent at least one model call.
     */
    public function recordUsage(int $toolsAvailable, int $toolsOffered, bool $ranked): void
    {
        if ($this->calls === 0) {
            return;
        }

        $scopes = [];
        if ($this->metered) {
            foreach ($this->scopes as $scope) {
                try {
                    $scopes[$scope->kind] = ['used' => $this->ledger->used($scope, $this->day), 'limit' => $scope->limit];
                } catch (StoreFailure) {
                    // The record is best effort.
                }
            }
        }

        $pricing = $this->config->hasPricing();

        $this->audit->usageRecorded([
            'chat_id' => $this->chatId,
            'user_id' => $this->ctx->user()->getAuthIdentifier(),
            'guard' => $this->ctx->guard(),
            'tenant' => $this->tenant,
            'day' => $this->day,
            'timezone' => $this->clock->timezone(),
            'calls' => $this->calls,
            'tokens' => $this->tokens,
            'counted' => $this->counted,
            'estimated_cost' => $pricing ? $this->costMicros / 1e6 : null,
            'currency' => $pricing ? $this->config->currency() : null,
            'scopes' => $scopes,
            'metered' => $this->metered,
            'tools_available' => $toolsAvailable,
            'tools_offered' => $toolsOffered,
            'ranked' => $ranked,
        ]);
    }

    private function estimate(LlmRequest $request): int
    {
        return $this->counter->estimateInput($request, $this->previousUsage);
    }

    /**
     * @return array{stop: string, guardrail: array<string, mixed>}
     */
    private function stop(string $stop, ?string $scope, ?int $retryAfter): array
    {
        return ['stop' => $stop, 'guardrail' => ['status' => $stop, 'scope' => $scope, 'retry_after' => $retryAfter, 'before_model' => $this->calls === 0]];
    }

    /**
     * @return array{stop: string, guardrail: array<string, mixed>}
     */
    private function budgetStop(UsageScope $scope): array
    {
        $this->trip('budget', 'budget_exceeded', $scope);

        return $this->stop('budget_exceeded', $scope->exposed(), $this->clock->secondsUntilReset());
    }

    /**
     * The store is unusable or failed. Closed: refuse. Open: carry on unmetered (audited once).
     *
     * @return array{stop: string, guardrail: array<string, mixed>}|null
     */
    private function storeFailed(string $why): ?array
    {
        if ($this->config->failOpen()) {
            $this->warn($why);
            $this->metered = false;

            if (! $this->storeTripped) {
                $this->trip('store', 'store_unavailable', null, null, 'open');
            }
            $this->storeTripped = true;

            return null;
        }

        // The end user only ever sees a generic 503; the operator gets the cause and both fixes here.
        $this->error('the usage counters cannot be used ('.$why.'), so chats are refused (on_store_failure=closed). Either set a real shared cache store via ai-assistant.guardrails.store / CACHE_DRIVER (redis, memcached, database, dynamodb; file on one server), or set AI_ASSISTANT_GUARDRAILS=false to run without guardrails.');
        $this->trip('store', 'store_unavailable', null, null, 'closed');

        return $this->stop('guardrails_unavailable', null, null);
    }

    private function trip(string $guardrail, string $reason, ?UsageScope $scope = null, ?string $tool = null, ?string $mode = null): void
    {
        $this->audit->guardrailTripped([
            'chat_id' => $this->chatId,
            'user_id' => $this->ctx->user()->getAuthIdentifier(),
            'guard' => $this->ctx->guard(),
            'tenant' => $this->tenant,
            'guardrail' => $guardrail,
            'reason' => $reason,
            'scope' => $scope !== null ? $scope->kind : null,
            'tool' => $tool,
            'mode' => $mode,
            'at' => Carbon::now()->toIso8601String(),
        ]);
    }

    private function error(string $message): void
    {
        try {
            Log::error('ai_assistant.guardrails: '.$message);
        } catch (\Throwable) {
            // Logging must not break a chat.
        }
    }

    private function warn(string $message): void
    {
        try {
            Log::warning('ai_assistant.guardrails: '.$message);
        } catch (\Throwable) {
            // Logging must not break a chat.
        }
    }
}
