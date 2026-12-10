<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;

/**
 * One published tool: what the model sees (name, description, input schema) and
 * the single route it is bound to.
 */
final class ToolDefinition
{
    /**
     * @param  array<string, mixed>  $inputSchema  JSON Schema (object, additionalProperties false).
     * @param  array{method: string, uri: string, route_name: ?string, action: string, path_params: list<string>, query_params: list<string>, auth_guards: list<string>}  $binding
     * @param  ?array{source: string, fields: list<string>, forced: bool, force_reason?: string, evidence_digest?: string}  $review  Signed override provenance; null = none (serialised exactly as in 1.1).
     */
    public function __construct(
        public string $name,
        public string $slug,
        public string $description,
        public array $inputSchema,
        public array $binding,
        public ?array $review = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ManifestInvalid
     */
    public static function fromArray(array $data): self
    {
        $binding = $data['binding'] ?? null;
        $schema = $data['input_schema'] ?? null;

        if (! is_string($data['name'] ?? null) || ! is_string($data['slug'] ?? null)
            || ! is_string($data['description'] ?? null) || ! is_array($schema) || ! is_array($binding)) {
            throw new ManifestInvalid('Malformed tool entry in manifest.');
        }

        foreach (['method', 'uri', 'action'] as $key) {
            if (! is_string($binding[$key] ?? null)) {
                throw new ManifestInvalid("Malformed tool binding ({$key}) in manifest.");
            }
        }

        return new self($data['name'], $data['slug'], $data['description'], $schema, [
            'method' => $binding['method'],
            'uri' => $binding['uri'],
            'route_name' => is_string($binding['route_name'] ?? null) ? $binding['route_name'] : null,
            'action' => $binding['action'],
            'path_params' => self::strings($binding['path_params'] ?? []),
            'query_params' => self::strings($binding['query_params'] ?? []),
            'auth_guards' => self::strings($binding['auth_guards'] ?? []),
        ], self::reviewFrom($data['review'] ?? null));
    }

    /**
     * The canonical array form (also what the manifest hash is computed from).
     * An empty `properties` map is kept an object so it serializes as `{}`.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $schema = $this->inputSchema;
        if (array_key_exists('properties', $schema) && $schema['properties'] === []) {
            $schema['properties'] = new \stdClass;
        }

        $out = [
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'input_schema' => $schema,
            'binding' => $this->binding,
        ];

        if ($this->review !== null) {
            $out['review'] = $this->review;
        }

        return $out;
    }

    /**
     * Was this tool published on a developer assertion instead of discovered evidence?
     */
    public function isForced(): bool
    {
        return ($this->review['forced'] ?? false) === true;
    }

    /**
     * @return list<string>
     */
    public function authGuards(): array
    {
        return $this->binding['auth_guards'];
    }

    /**
     * Only the known keys are kept: anything else a tamperer adds changes the
     * hash and is refused.
     *
     * @param  mixed  $review
     * @return ?array<string, mixed>
     *
     * @throws ManifestInvalid
     */
    private static function reviewFrom($review): ?array
    {
        if ($review === null) {
            return null;
        }

        if (! is_array($review) || ! is_string($review['source'] ?? null) || ! is_bool($review['forced'] ?? null) || ! is_array($review['fields'] ?? null)) {
            throw new ManifestInvalid('Malformed tool review block in manifest.');
        }

        $out = ['source' => $review['source'], 'fields' => self::strings($review['fields']), 'forced' => $review['forced']];

        foreach (['force_reason', 'evidence_digest'] as $key) {
            if (is_string($review[$key] ?? null)) {
                $out[$key] = $review[$key];
            }
        }

        return $out;
    }

    /**
     * @param  mixed  $value
     * @return list<string>
     */
    private static function strings($value): array
    {
        return is_array($value)
            ? array_values(array_map('strval', array_filter($value, 'is_scalar')))
            : [];
    }
}
