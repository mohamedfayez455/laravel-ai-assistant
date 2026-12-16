<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

/**
 * The parsed, validated `guardrails.*` and `budgets.*` configuration (ADR 0014 section 10). Pure: an invalid
 * value falls back to THAT KEY's default (never to "off"), and only an explicit 0 switches a limit off.
 * Every fallback is listed in warnings().
 */
final class GuardrailConfig
{
    public const WEIGHT_KEYS = ['input', 'output', 'cache_creation', 'cache_read'];

    public const DEFAULT_PREFIX = 'ai-assistant:guardrails:';

    public const DEFAULT_USER_DAILY = 200000;

    public const DEFAULT_TOOL_CALLS_PER_MINUTE = 60;

    private bool $enabled = true;

    private ?string $store;

    private string $prefix;

    private string $onStoreFailure;

    private int $maxIdentical;

    private int $maxErrors;

    private int $chatsPerMinute;

    private int $toolCallsPerMinute;

    private int $perUser;

    private int $perTenant;

    private int $global;

    private string $timezone;

    /** @var array<string, float> */
    private array $weights = [];

    private string $currency;

    /** @var array<string, ?float> */
    private array $prices = [];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param  array<string, mixed>  $guardrails  `ai-assistant.guardrails`
     * @param  array<string, mixed>  $budgets  `ai-assistant.budgets`
     */
    public function __construct(array $guardrails = [], array $budgets = [])
    {
        $this->enabled = $this->flag($guardrails['enabled'] ?? null);

        $store = $guardrails['store'] ?? null;
        $this->store = is_string($store) && $store !== '' ? $store : null;

        $prefix = $guardrails['prefix'] ?? null;
        $this->prefix = is_string($prefix) && $prefix !== '' ? $prefix : self::DEFAULT_PREFIX;

        $mode = $guardrails['on_store_failure'] ?? 'closed';
        if ($mode !== 'closed' && $mode !== 'open') {
            $mode = 'closed';
            $this->warnings[] = 'guardrails.on_store_failure must be "closed" or "open"; using "closed".';
        }
        $this->onStoreFailure = $mode;

        $this->maxIdentical = $this->limit($guardrails, 'guardrails.max_identical_tool_calls', 'max_identical_tool_calls', 2);
        $this->maxErrors = $this->limit($guardrails, 'guardrails.max_consecutive_tool_errors', 'max_consecutive_tool_errors', 3);
        $this->chatsPerMinute = $this->limit($guardrails, 'guardrails.chats_per_minute', 'chats_per_minute', 0);
        $this->toolCallsPerMinute = $this->limit($guardrails, 'guardrails.tool_calls_per_minute', 'tool_calls_per_minute', self::DEFAULT_TOOL_CALLS_PER_MINUTE);

        $this->perUser = $this->limit($budgets, 'budgets.per_user_daily', 'per_user_daily', self::DEFAULT_USER_DAILY);
        $this->perTenant = $this->limit($budgets, 'budgets.per_tenant_daily', 'per_tenant_daily', 0);
        $this->global = $this->limit($budgets, 'budgets.global_daily', 'global_daily', 0);

        $this->timezone = $this->zone($budgets['timezone'] ?? 'UTC');

        $weights = is_array($budgets['weights'] ?? null) ? $budgets['weights'] : [];
        foreach (self::WEIGHT_KEYS as $key) {
            $this->weights[$key] = $this->weight($weights, $key);
        }

        $pricing = is_array($budgets['pricing'] ?? null) ? $budgets['pricing'] : [];
        $currency = $pricing['currency'] ?? 'USD';
        $this->currency = is_string($currency) && $currency !== '' ? $currency : 'USD';
        foreach (self::WEIGHT_KEYS as $key) {
            $this->prices[$key] = $this->price($pricing, $key);
        }
    }

    /**
     * The master switch (`guardrails.enabled`). Off: no store access, no budgets, no loop or rate guards, no usage record.
     */
    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function storeName(): ?string
    {
        return $this->store;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function failOpen(): bool
    {
        return $this->onStoreFailure === 'open';
    }

    public function onStoreFailure(): string
    {
        return $this->onStoreFailure;
    }

    public function maxIdenticalToolCalls(): int
    {
        return $this->maxIdentical;
    }

    public function maxConsecutiveToolErrors(): int
    {
        return $this->maxErrors;
    }

    public function chatsPerMinute(): int
    {
        return $this->chatsPerMinute;
    }

    public function toolCallsPerMinute(): int
    {
        return $this->toolCallsPerMinute;
    }

    public function perUserDaily(): int
    {
        return $this->perUser;
    }

    public function perTenantDaily(): int
    {
        return $this->perTenant;
    }

    public function globalDaily(): int
    {
        return $this->global;
    }

    public function timezone(): string
    {
        return $this->timezone;
    }

    /**
     * @return array<string, float>
     */
    public function weights(): array
    {
        return $this->weights;
    }

    /**
     * Price per million tokens by token type; null = not configured.
     *
     * @return array<string, ?float>
     */
    public function prices(): array
    {
        return $this->prices;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function hasPricing(): bool
    {
        return array_filter($this->prices, static fn ($p): bool => $p !== null) !== [];
    }

    /**
     * Is any limit that needs the counter store switched on (a budget or a rate limit)?
     */
    public function storeBacked(): bool
    {
        return $this->enabled && ($this->perUser > 0 || $this->perTenant > 0 || $this->global > 0
            || $this->chatsPerMinute > 0 || $this->toolCallsPerMinute > 0);
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function limit(array $source, string $path, string $key, int $default): int
    {
        $raw = $source[$key] ?? null;

        // An env() value arrives raw: unset or empty means "not configured", never "off".
        if (is_string($raw)) {
            $raw = trim($raw);
        }

        if ($raw === null || $raw === '') {
            return $default;
        }

        if (is_int($raw) && $raw >= 0) {
            return $raw;
        }

        if (is_string($raw) && preg_match('/^\d{1,15}$/D', $raw) === 1) {
            return (int) $raw;
        }

        if (is_float($raw) && is_finite($raw) && $raw >= 0 && floor($raw) === $raw && $raw < 1e15) {
            return (int) $raw;
        }

        $this->warnings[] = $path.' must be a non-negative integer; using the default '.$default.'.';

        return $default;
    }

    /**
     * The master switch: only an explicit false-like value turns the guardrails off.
     */
    private function flag(mixed $raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }

        if ($raw === null || $raw === '') {
            return true;
        }

        if (is_int($raw) && ($raw === 0 || $raw === 1)) {
            return $raw === 1;
        }

        if (is_string($raw)) {
            $value = strtolower(trim($raw));

            if (in_array($value, ['0', 'false', 'off', 'no'], true)) {
                return false;
            }

            if (in_array($value, ['', '1', 'true', 'on', 'yes'], true)) {
                return true;
            }
        }

        $this->warnings[] = 'guardrails.enabled must be true or false; using true.';

        return true;
    }

    private function zone(mixed $raw): string
    {
        if (is_string($raw) && $raw !== '') {
            try {
                new \DateTimeZone($raw);

                return $raw;
            } catch (\Throwable) {
                // Falls through to the warning.
            }
        }

        $this->warnings[] = 'budgets.timezone is not a valid time zone; using UTC.';

        return 'UTC';
    }

    /**
     * @param  array<string, mixed>  $weights
     */
    private function weight(array $weights, string $key): float
    {
        $raw = $weights[$key] ?? 1.0;

        if ((is_int($raw) || is_float($raw)) && is_finite((float) $raw) && $raw >= 0) {
            return (float) $raw;
        }

        // An invalid weight must never make tokens free.
        $this->warnings[] = 'budgets.weights.'.$key.' must be a number >= 0; using 1.0.';

        return 1.0;
    }

    /**
     * @param  array<string, mixed>  $pricing
     */
    private function price(array $pricing, string $key): ?float
    {
        $raw = $pricing[$key] ?? null;

        if ($raw === null) {
            return null;
        }

        if ((is_int($raw) || is_float($raw)) && is_finite((float) $raw) && $raw >= 0) {
            return (float) $raw;
        }

        $this->warnings[] = 'budgets.pricing.'.$key.' must be a number >= 0; ignored.';

        return null;
    }
}
