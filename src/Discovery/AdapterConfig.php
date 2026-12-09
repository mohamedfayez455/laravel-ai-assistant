<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

/**
 * The normalized, opt-in "adapter" settings under `ai-assistant.discovery.*` that teach the analysis about
 * project conventions (auth helpers, untyped repository properties, dotted owner columns, owner-check helpers).
 *
 * Every adapter is read as DATA and only ever ADDS recognition of a shape; none of them relaxes the soundness
 * rules (polarity, flow, caller identity) the analyzers apply to the shapes they recognise.
 */
final class AdapterConfig
{
    /** Always recognised as "the caller's id" accessors on the authenticated user object. */
    public const DEFAULT_ID_METHODS = ['getKey', 'getAuthIdentifier'];

    public const MAX_DELEGATION_DEPTH = 3;

    /** @var list<string> Global function names (as written, no leading backslash). */
    public array $authHelpers = [];

    /** @var list<string> Built-in id accessors plus the configured extras. */
    public array $authIdMethods = self::DEFAULT_ID_METHODS;

    /** @var array<string, array<string, string>> class FQCN or '*' => [property => class FQCN] */
    public array $propertyTypes = [];

    /** @var list<array{property: string, constant: string, map: string}> */
    public array $propertyTypeResolvers = [];

    /** @var array<string, list<string>> owner column (possibly dotted) => companion columns required in the same chain */
    public array $ownerColumns = [];

    /** @var array<string, array{model: int, user: int}> function name or `Fqcn::method` => argument positions */
    public array $ownershipChecks = [];

    public int $delegationDepth = 1;

    /**
     * @param  array<string, mixed>  $discovery  The `ai-assistant.discovery` config array.
     */
    public static function fromArray(array $discovery): self
    {
        $config = new self;

        foreach ((array) ($discovery['auth_helpers'] ?? []) as $name) {
            if (is_string($name) && trim($name, " \\\t") !== '') {
                $config->authHelpers[] = trim($name, " \\\t");
            }
        }

        foreach ((array) ($discovery['auth_id_methods'] ?? []) as $name) {
            if (is_string($name) && trim($name) !== '') {
                $config->authIdMethods[] = trim($name);
            }
        }
        $config->authIdMethods = array_values(array_unique($config->authIdMethods));

        foreach ((array) ($discovery['property_types'] ?? []) as $class => $props) {
            if (! is_string($class) || ! is_array($props)) {
                continue;
            }
            foreach ($props as $prop => $type) {
                if (is_string($prop) && is_string($type) && ltrim($type, '\\') !== '') {
                    $config->propertyTypes[$class === '*' ? '*' : ltrim($class, '\\')][$prop] = ltrim($type, '\\');
                }
            }
        }

        foreach ((array) ($discovery['property_type_resolvers'] ?? []) as $rule) {
            if (is_array($rule)
                && is_string($rule['property'] ?? null) && $rule['property'] !== ''
                && is_string($rule['constant'] ?? null) && $rule['constant'] !== ''
                && is_string($rule['map'] ?? null) && self::validMap($rule['map'])) {
                $config->propertyTypeResolvers[] = ['property' => $rule['property'], 'constant' => $rule['constant'], 'map' => $rule['map']];
            }
        }

        foreach ((array) ($discovery['owner_columns'] ?? []) as $key => $value) {
            if (is_int($key) && is_string($value) && $value !== '') {
                $config->ownerColumns[$value] ??= [];
            } elseif (is_string($key) && $key !== '' && is_array($value)) {
                $requires = array_values(array_filter((array) ($value['requires'] ?? []), static fn ($c): bool => is_string($c) && $c !== ''));
                $config->ownerColumns[$key] = $requires;
            }
        }

        foreach ((array) ($discovery['ownership_checks'] ?? []) as $name => $positions) {
            if (is_string($name) && $name !== '' && is_array($positions)
                && is_int($positions['model'] ?? null) && is_int($positions['user'] ?? null)
                && $positions['model'] >= 0 && $positions['user'] >= 0 && $positions['model'] !== $positions['user']) {
                $config->ownershipChecks[ltrim($name, '\\')] = ['model' => $positions['model'], 'user' => $positions['user']];
            }
        }

        $depth = $discovery['delegation_depth'] ?? 1;
        $config->delegationDepth = max(1, min(self::MAX_DELEGATION_DEPTH, is_numeric($depth) ? (int) $depth : 1));

        return $config;
    }

    /** `class` (the constant holds a class-string) or `relative/path.php:dotted.key`. */
    public static function validMap(string $map): bool
    {
        return $map === 'class' || preg_match('/^[^:]+\.php:[A-Za-z0-9_.\-]+$/', $map) === 1;
    }

    /**
     * Relative path + dotted key of a `path:key` map.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function splitMap(string $map): ?array
    {
        if ($map === 'class' || ! self::validMap($map)) {
            return null;
        }

        $at = (int) strrpos($map, ':');

        return [substr($map, 0, $at), substr($map, $at + 1)];
    }

    /**
     * Config data files the analysis reads (they must change the cache fingerprint).
     *
     * @return list<string> relative paths
     */
    public function dataFiles(): array
    {
        $files = [];

        foreach ($this->propertyTypeResolvers as $rule) {
            $split = self::splitMap($rule['map']);
            if ($split !== null) {
                $files[$split[0]] = true;
            }
        }

        return array_keys($files);
    }

    public function hasOwnerColumns(): bool
    {
        return $this->ownerColumns !== [];
    }

    /** A stable string covering every adapter setting; part of the analysis cache key. */
    public function salt(): string
    {
        return 'adapters:'.hash('sha256', (string) json_encode([
            $this->authHelpers,
            $this->authIdMethods,
            $this->propertyTypes,
            $this->propertyTypeResolvers,
            $this->ownerColumns,
            $this->ownershipChecks,
            $this->delegationDepth,
        ]));
    }
}
