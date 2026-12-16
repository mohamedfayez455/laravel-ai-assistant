<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

use Illuminate\Contracts\Auth\Authenticatable;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\UserUnidentified;

/**
 * One budget scope: a kind (user, tenant, global), the hash that identifies it in cache keys and its limit.
 */
final class UsageScope
{
    public const USER = 'user';

    public const TENANT = 'tenant';

    public const GLOBAL = 'global';

    /**
     * @param  int  $limit  tokens per day, 0 = unlimited
     * @param  string|null  $tenantKey  the resolved tenant key (audit and operator use only; never shown to users)
     */
    public function __construct(
        public string $kind,
        public string $keyHash,
        public int $limit,
        public string $prefix = GuardrailConfig::DEFAULT_PREFIX,
        public ?string $tenantKey = null,
    ) {}

    /**
     * The user identity: class and identifier, not the guard and not the tenant (one person, one budget).
     */
    public static function userHash(Authenticatable $user): string
    {
        if (! self::identified($user)) {
            throw new UserUnidentified('The user has no usable identifier.');
        }

        return hash('sha256', 'user|'.get_class($user).'|'.self::identifier($user));
    }

    /**
     * Does this user have a scalar, non-empty auth identifier? Without one every such user would share one bucket.
     */
    public static function identified(Authenticatable $user): bool
    {
        return self::identifier($user) !== '';
    }

    public static function tenantHash(string $tenantKey): string
    {
        return hash('sha256', 'tenant|'.$tenantKey);
    }

    public function counterKey(string $day): string
    {
        return $this->prefix.'b:'.$this->kind.':'.$day.':'.$this->keyHash;
    }

    public function costKey(string $day): string
    {
        return $this->counterKey($day).':cost';
    }

    /**
     * What a user may be told: `user` or `shared` (tenant and global are merged on purpose).
     */
    public function exposed(): string
    {
        return $this->kind === self::USER ? 'user' : 'shared';
    }

    private static function identifier(Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();

        return is_scalar($id) && ! is_bool($id) ? (string) $id : '';
    }
}
