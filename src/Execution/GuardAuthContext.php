<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\Exceptions\NoAuthenticatedUser;

/**
 * The default AuthContext: a user plus the guard that authenticated them.
 *
 * Trusted host input. It is built from host code or the authenticated request,
 * never from the model or the chat payload.
 */
final class GuardAuthContext implements AuthContext
{
    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(
        private ?Authenticatable $user,
        private ?string $guard,
        private array $headers = [],
    ) {}

    /**
     * The default guard (as set by the outer route's `auth:x` middleware) and
     * the user it has already resolved. Without a user the context is created
     * anyway; user() then throws NoAuthenticatedUser (the gateway reports it
     * as an `unauthenticated` result).
     */
    public static function current(): self
    {
        $auth = Container::getInstance()->make('auth');
        $name = $auth->getDefaultDriver();

        return new self($auth->guard($name)->user(), $name);
    }

    /**
     * An explicit user, e.g. for console, queue or test use.
     *
     * @param  array<string, string>  $headers
     */
    public static function for(Authenticatable $user, ?string $guard = null, array $headers = []): self
    {
        return new self($user, $guard, $headers);
    }

    public function user(): Authenticatable
    {
        return $this->user ?? throw new NoAuthenticatedUser('No authenticated user.');
    }

    public function hasUser(): bool
    {
        return $this->user !== null;
    }

    public function guard(): ?string
    {
        return $this->guard;
    }

    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * @return null
     */
    public function tenantId()
    {
        return null;
    }
}
