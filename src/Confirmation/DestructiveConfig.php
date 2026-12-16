<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

/**
 * The `ai-assistant.destructive` config (ADR 0015 §8), read with defaults: `mergeConfigFrom` is shallow, so a config
 * published before 1.7 lacks every key. Immutable.
 */
final class DestructiveConfig
{
    public const DEFAULT_ABILITY = 'ai-assistant.destructive';

    public const DEFAULT_PASSWORD_TIMEOUT = 900;

    public const MIN_PASSWORD_TIMEOUT = 60;

    public const MAX_PASSWORD_TIMEOUT = 3600;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private array $config = []) {}

    /** The Gate ability that admits a user to destructive tools (checked in addition to the host route's authorization). */
    public function ability(): string
    {
        $ability = $this->config['ability'] ?? null;

        return is_string($ability) && trim($ability) !== '' ? trim($ability) : self::DEFAULT_ABILITY;
    }

    /** Seconds a password confirmation stays fresh: clamped to 60-3600, independent of `auth.password_timeout`. */
    public function passwordTimeout(): int
    {
        $value = $this->config['password_timeout'] ?? self::DEFAULT_PASSWORD_TIMEOUT;

        return max(self::MIN_PASSWORD_TIMEOUT, min(self::MAX_PASSWORD_TIMEOUT, is_numeric($value) ? (int) $value : self::DEFAULT_PASSWORD_TIMEOUT));
    }

    public function sessionKey(): string
    {
        $key = $this->config['session_key'] ?? null;

        return is_string($key) && $key !== '' ? $key : 'auth.password_confirmed_at';
    }

    public function passwordConfirmRoute(): string
    {
        $route = $this->config['password_confirm_route'] ?? null;

        return is_string($route) && $route !== '' ? $route : 'password.confirm';
    }

    public function ttl(): int
    {
        return $this->positive('ttl', 300);
    }

    public function maxPerChat(): int
    {
        return $this->positive('max_per_chat', 1);
    }

    public function maxPendingPerUser(): int
    {
        return $this->positive('max_pending_per_user', 3);
    }

    public function confirmsPerHour(): int
    {
        return $this->positive('confirms_per_hour', 10);
    }

    public function logTargetKey(): bool
    {
        return (bool) ($this->config['log_target_key'] ?? true);
    }

    private function positive(string $key, int $default): int
    {
        $value = $this->config[$key] ?? $default;

        return is_numeric($value) && (int) $value >= 1 ? (int) $value : $default;
    }
}
