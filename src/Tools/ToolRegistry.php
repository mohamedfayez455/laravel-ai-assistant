<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;

/**
 * Runtime view of the published manifest. `tools.exclude` is re-applied on every
 * lookup, so it works as a kill switch without republishing.
 */
final class ToolRegistry
{
    /**
     * @param  list<string>  $exclude
     */
    public function __construct(private string $manifestPath, private array $exclude = [], private ?string $hashKey = null) {}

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
            fn (ToolDefinition $t): bool => ! $this->excluded($t),
        ));
    }

    /**
     * @throws ManifestInvalid
     */
    public function find(string $name): ?ToolDefinition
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
            static fn (ToolDefinition $t): bool => $t->authGuards() === [] || in_array($guard, $t->authGuards(), true),
        ));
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
