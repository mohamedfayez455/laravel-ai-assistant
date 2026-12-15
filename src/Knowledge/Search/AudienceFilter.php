<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Search;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;

/**
 * Decides whether the context's user may retrieve a document, from its audience tokens (OR).
 * Abilities go through the host's Gate as the context user; an undefined ability is denied by the
 * Gate and an exception from a Gate callback counts as denied. Each distinct ability is evaluated
 * at most once per filter instance (one search).
 */
final class AudienceFilter
{
    /** @var array<string, bool> */
    private array $abilityCache = [];

    private bool $userLoaded = false;

    private ?Authenticatable $user = null;

    private function __construct(
        private ?AuthContext $ctx,
        private ?Gate $gate,
        private bool $unrestricted,
    ) {}

    public static function forContext(AuthContext $ctx, Gate $gate): self
    {
        return new self($ctx, $gate, false);
    }

    /**
     * No user: only `public` documents are visible.
     */
    public static function anonymous(): self
    {
        return new self(null, null, false);
    }

    /**
     * Every document is visible (CLI debugging only).
     */
    public static function unrestricted(): self
    {
        return new self(null, null, true);
    }

    /**
     * @param  list<string>  $audience  canonical tokens
     */
    public function allows(array $audience): bool
    {
        if ($this->unrestricted) {
            return true;
        }

        $abilities = [];

        foreach ($audience as $token) {
            if ($token === Audience::PUBLIC) {
                return true;
            }

            if ($token === Audience::USERS) {
                if ($this->user() !== null) {
                    return true;
                }

                continue;
            }

            if (str_starts_with($token, 'guard:')) {
                // No fallback to the default guard: a context that does not name its guard (an explicit
                // context for a job or service call) must not match `guard:admin` just because admin is
                // the default. The live request context (GuardAuthContext::current()) carries its guard.
                $guard = $this->ctx?->guard();

                if ($guard !== null && $guard === substr($token, 6)) {
                    return true;
                }

                continue;
            }

            if (str_starts_with($token, 'ability:')) {
                $abilities[] = substr($token, 8);
            }
        }

        foreach ($abilities as $ability) {
            if ($this->ability($ability)) {
                return true;
            }
        }

        return false;
    }

    private function user(): ?Authenticatable
    {
        if (! $this->userLoaded) {
            $this->userLoaded = true;

            try {
                $this->user = $this->ctx?->user();
            } catch (\Throwable) {
                $this->user = null;
            }
        }

        return $this->user;
    }

    private function ability(string $ability): bool
    {
        if (isset($this->abilityCache[$ability])) {
            return $this->abilityCache[$ability];
        }

        $user = $this->user();

        if ($user === null || $this->gate === null) {
            return $this->abilityCache[$ability] = false;
        }

        try {
            return $this->abilityCache[$ability] = (bool) $this->gate->forUser($user)->allows($ability);
        } catch (\Throwable) {
            return $this->abilityCache[$ability] = false;
        }
    }
}
