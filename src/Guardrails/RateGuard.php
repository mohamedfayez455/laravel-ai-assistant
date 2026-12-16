<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\StoreFailure;

/**
 * Per-user per-minute limits over Laravel's RateLimiter (hit, availableIn, clear only). Hit first, then compare, so
 * concurrent requests cannot both pass a check.
 */
final class RateGuard
{
    public function __construct(private GuardrailStore $store, private GuardrailConfig $config) {}

    /**
     * Seconds until another chat may start, or null when this one may.
     *
     * @throws StoreFailure
     */
    public function hitChat(AuthContext $ctx): ?int
    {
        return $this->hit('chat', $ctx, $this->config->chatsPerMinute());
    }

    /**
     * Seconds until another tool call may run, or null when this one may.
     *
     * @throws StoreFailure
     */
    public function hitTool(AuthContext $ctx): ?int
    {
        return $this->hit('tool', $ctx, $this->config->toolCallsPerMinute());
    }

    /**
     * @throws StoreFailure
     */
    private function hit(string $kind, AuthContext $ctx, int $max): ?int
    {
        if ($max <= 0) {
            return null;
        }

        $key = $this->config->prefix().'r:'.$kind.':'.UsageScope::userHash($ctx->user());

        try {
            $limiter = $this->store->rateLimiter();

            if ((int) $limiter->hit($key, 60) <= $max) {
                return null;
            }

            return max(1, (int) $limiter->availableIn($key));
        } catch (StoreFailure $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new StoreFailure('The guardrail cache store failed.', 0, $e);
        }
    }
}
