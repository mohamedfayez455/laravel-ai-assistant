<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

use Illuminate\Contracts\Auth\Access\Gate;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Review\SoftDeleteProbe;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;

/**
 * The runtime admission to destructive tools (ADR 0015 §2.D and §4): the host's Gate ability (in addition to the
 * host route's own authorization), the suspension marker and the soft-delete probe. Everything is read on every call
 * and fails closed. Holds collaborators and readers only.
 *
 * `Gate::has()` is checked BEFORE the ability is evaluated: `Gate::before` callbacks run only after it, so an
 * undefined ability can never be granted by a super-admin `before` hook.
 */
final class DestructiveAuthorizer
{
    public const ABILITY_UNDEFINED = 'ability_undefined';

    public const ABILITY_DENIED = 'ability_denied';

    public const SUSPENDED = 'destructive_suspended';

    public const PROBE_FAILED = 'soft_delete_probe_failed';

    /**
     * @param  \Closure(): DestructiveConfig  $config  `ai-assistant.destructive`, read live.
     * @param  \Closure(): bool  $enabled  `tools.allow_destructive` AND `audit.enabled`, read live.
     */
    public function __construct(
        private Gate $gate,
        private \Closure $config,
        private \Closure $enabled,
        private DestructiveSuspensions $suspensions,
        private SoftDeleteProbe $probe,
    ) {}

    /**
     * Are the destructive runtime switches on (allow_destructive and audit.enabled)?
     */
    public function enabled(): bool
    {
        return (bool) ($this->enabled)();
    }

    public function config(): DestructiveConfig
    {
        return ($this->config)();
    }

    public function suspensions(): DestructiveSuspensions
    {
        return $this->suspensions;
    }

    /**
     * Why this tool cannot be offered or run for ANYONE right now (ability undefined, suspended, probe failed), else null.
     */
    public function toolRefusal(ToolDefinition $tool): ?string
    {
        try {
            if (! $this->gate->has($this->config()->ability())) {
                return self::ABILITY_UNDEFINED;
            }

            if ($this->suspensions->isSuspended($tool->slug)) {
                return self::SUSPENDED;
            }

            return $this->probe->refusal((string) ($tool->binding['soft_delete']['model'] ?? '')) === null ? null : self::PROBE_FAILED;
        } catch (\Throwable) {
            return self::PROBE_FAILED;
        }
    }

    /**
     * Why THIS user may not run the tool: the ability is undefined, or the ability denies them. null = allowed.
     *
     * @param  ?string  $key  The record key (path value) when a concrete deletion is being checked.
     */
    public function userRefusal(AuthContext $ctx, ToolDefinition $tool, ?string $key = null): ?string
    {
        $soft = $tool->binding['soft_delete'] ?? [];

        return $this->intentRefusal($ctx, new DestructiveIntent($tool->name, $tool->slug, (string) ($soft['model'] ?? ''), (string) ($soft['placeholder'] ?? ''), $key));
    }

    /**
     * Like userRefusal() for an intent that is already built (a stored confirmation).
     */
    public function intentRefusal(AuthContext $ctx, DestructiveIntent $intent): ?string
    {
        try {
            $ability = $this->config()->ability();

            // Undefined: nobody, whatever a Gate::before hook says.
            if (! $this->gate->has($ability)) {
                return self::ABILITY_UNDEFINED;
            }

            return $this->gate->forUser($ctx->user())->inspect($ability, [$intent])->allowed() ? null : self::ABILITY_DENIED;
        } catch (\Throwable) {
            return self::ABILITY_DENIED;
        }
    }

    /**
     * Is this tool worth offering to this user? (Never grants anything: propose and confirm check again.)
     */
    public function allows(AuthContext $ctx, ToolDefinition $tool): bool
    {
        return $this->userRefusal($ctx, $tool) === null;
    }
}
