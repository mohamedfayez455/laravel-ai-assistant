<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

use MohamedFayez\AiAssistant\Confirmation\DestructiveAuthorizer;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;

/**
 * Runtime view of the published manifest. `tools.exclude` and
 * `tools.allow_forced_reads = false` are re-applied on every lookup, so they work
 * as kill switches without republishing (forced reads are hidden, so the
 * gateway also refuses them). Write tools are visible only with
 * `tools.allow_writes`, a signed manifest and a usable confirmation store. Destructive tools (ADR 0015) additionally need
 * `tools.allow_destructive`, `audit.enabled`, a defined Gate ability, no suspension and a passing soft-delete probe, and
 * forContext() drops them for a user the ability does not admit.
 */
final class ToolRegistry
{
    /**
     * @param  list<string>  $exclude
     * @param  ?\Closure(): bool  $storeUsable  Is the confirmation store usable? Called lazily, only for a write tool and only when
     *                                          allow_writes is on, so read-only installs never touch the cache. null = not usable.
     * @param  ?\Closure(): DestructiveAuthorizer  $destructive  Built lazily, only for a destructive tool and only when allow_destructive is on:
     *                                                           installs with the tier off never call the Gate or the cache for it. null = tier not available.
     */
    public function __construct(
        private string $manifestPath,
        private array $exclude = [],
        private ?string $hashKey = null,
        private bool $allowForced = true,
        private bool $allowWrites = false,
        private ?\Closure $storeUsable = null,
        private bool $allowDestructive = false,
        private bool $auditEnabled = false,
        private ?\Closure $destructive = null,
    ) {}

    /**
     * @throws ManifestInvalid
     */
    public function manifest(): ToolManifest
    {
        return ToolManifest::load($this->manifestPath, $this->hashKey);
    }

    /**
     * @return list<ToolDefinition>
     *
     * @throws ManifestInvalid
     */
    public function all(): array
    {
        return array_values(array_filter(
            $this->manifest()->tools,
            fn (ToolDefinition $t): bool => ! $this->excluded($t) && $this->visible($t),
        ));
    }

    /**
     * @throws ManifestInvalid
     */
    public function find(string $name): ?ToolDefinition
    {
        $tool = $this->manifest()->tool($name);

        return $tool !== null && ! $this->excluded($tool) && $this->visible($tool) ? $tool : null;
    }

    /**
     * A tool of the manifest by name, whatever its visibility, unless `tools.exclude` removes it. Only for callers that
     * must tell WHY a tool is not available (a refused proposal); never use it to run or offer a tool.
     *
     * @throws ManifestInvalid
     */
    public function lookup(string $name): ?ToolDefinition
    {
        $tool = $this->manifest()->tool($name);

        return $tool !== null && ! $this->excluded($tool) ? $tool : null;
    }

    /**
     * Tools worth advertising for this context: those whose route does not
     * require a guard other than the context's. Usability, not security.
     *
     * @return list<ToolDefinition>
     *
     * @throws ManifestInvalid
     */
    public function forContext(AuthContext $ctx): array
    {
        $guard = $ctx->guard() ?? (string) config('auth.defaults.guard');

        return array_values(array_filter(
            $this->all(),
            fn (ToolDefinition $t): bool => ($t->authGuards() === [] || in_array($guard, $t->authGuards(), true))
                // The model is never offered a deletion the user could not confirm.
                && (! $t->isDestructive() || $this->authorizer()->allows($ctx, $t)),
        ));
    }

    private function visible(ToolDefinition $tool): bool
    {
        // Destructive tools (ADR 0015 §2.D): the write conditions plus allow_destructive, audit.enabled, the
        // Gate ability defined, not suspended, the soft-delete probe. Nothing of this runs while allow_destructive is off.
        if ($tool->isDestructive()) {
            return $this->allowWrites && $this->hashKey !== null && $this->storeUsable !== null && $this->allowDestructive && $this->auditEnabled
                && (bool) ($this->storeUsable)() && $this->destructive !== null && $this->authorizer()->toolRefusal($tool) === null;
        }

        // Writes need all three: the runtime switch, a SIGNED manifest and a usable confirmation store.
        if ($tool->isWrite()) {
            return $this->allowWrites && $this->hashKey !== null && $this->storeUsable !== null && (bool) ($this->storeUsable)();
        }

        // Forced reads exist only in a SIGNED manifest: an unkeyed (plain sha256) one can be forged.
        return ! $tool->isForced() || ($this->allowForced && $this->hashKey !== null);
    }

    private function excluded(ToolDefinition $tool): bool
    {
        foreach ($this->exclude as $pattern) {
            if (ManifestPublisher::matches($tool->slug, (string) $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function authorizer(): DestructiveAuthorizer
    {
        if ($this->destructive === null) {
            throw new \LogicException('The destructive tier is not available.');
        }

        return ($this->destructive)();
    }
}
