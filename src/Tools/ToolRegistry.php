<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;

/**
 * Runtime view of the published manifest. `tools.exclude` and
 * `tools.allow_forced_reads = false` are re-applied on every lookup, so they work
 * as kill switches without republishing (forced reads are hidden, so the
 * gateway also refuses them).
 */
final class ToolRegistry
{
    /**
     * @param  list<string>  $exclude
     */
    public function __construct(private string $manifestPath, private array $exclude = [], private ?string $hashKey = null, private bool $allowForced = true) {}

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
            static fn (ToolDefinition $t): bool => $t->authGuards() === [] || in_array($guard, $t->authGuards(), true),
        ));
    }

    private function visible(ToolDefinition $tool): bool
    {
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
}
