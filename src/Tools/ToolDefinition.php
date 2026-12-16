<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Review\Canonical;

/**
 * One published tool: what the model sees (name, description, input schema) and
 * the single route it is bound to.
 */
final class ToolDefinition
{
    /**
     * Where the package's own text starts in a destructive tool's description (ManifestPublisher appends it). Ranking
     * never scores against it, so the words "delete", "record" and "DESTRUCTIVE" there cannot offer the tool.
     */
    public const DESTRUCTIVE_MARKER = 'DESTRUCTIVE — deletes one record:';

    /**
     * @param  array<string, mixed>  $inputSchema  JSON Schema (object, additionalProperties false).
     * @param  array{method: string, uri: string, route_name: ?string, action: string, path_params: list<string>, query_params: list<string>, body_params?: list<string>, auth_guards: list<string>, soft_delete?: array{model: string, param: string, placeholder: string}}  $binding  `body_params` only on writes and destructive tools, `soft_delete` only on destructive ones.
     * @param  ?array{source: string, fields: list<string>, forced: bool, force_reason?: string, evidence_digest?: string, write_signoff?: array{reason: string, evidence_digest: string, tests: bool}, destructive_signoff?: array{reason: string, evidence_digest: string, tests: bool, model: string}}  $review  Signed override provenance; null = none (serialised exactly as in 1.1).
     * @param  string  $kind  `read` (default, not serialised), `write` or `destructive` (both serialised, with `confirm`).
     */
    public function __construct(
        public string $name,
        public string $slug,
        public string $description,
        public array $inputSchema,
        public array $binding,
        public ?array $review = null,
        public string $kind = 'read',
        public bool $confirm = false,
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

        $review = self::reviewFrom($data['review'] ?? null);
        $kind = $data['kind'] ?? 'read';
        $confirm = $data['confirm'] ?? false;

        if (! in_array($kind, ['read', 'write', 'destructive'], true) || ! is_bool($confirm)) {
            throw new ManifestInvalid('Malformed tool kind in manifest.');
        }

        $destructive = $binding['method'] === 'DELETE' || $kind === 'destructive'
            || ($review !== null && isset($review['destructive_signoff'])) || array_key_exists('soft_delete', $binding);

        if ($destructive) {
            return self::destructiveFrom($data, $binding, $review, $kind, $confirm);
        }

        // Writes: method != GET <=> kind = write <=> confirm = true <=> a signed-off review block. Anything else is a forgery.
        $write = $binding['method'] !== 'GET';
        $signed = $review !== null && isset($review['write_signoff']);

        if ($write !== ($kind === 'write') || $write !== $confirm || $write !== $signed || array_key_exists('body_params', $binding) !== $write
            || ($write && ! in_array($binding['method'], ['POST', 'PUT', 'PATCH'], true))
            || ($write && ($review['forced'] ?? false) !== false)) {
            throw new ManifestInvalid('Inconsistent write tool entry in manifest.');
        }

        $out = [
            'method' => $binding['method'],
            'uri' => $binding['uri'],
            'route_name' => is_string($binding['route_name'] ?? null) ? $binding['route_name'] : null,
            'action' => $binding['action'],
            'path_params' => self::strings($binding['path_params'] ?? []),
            'query_params' => self::strings($binding['query_params'] ?? []),
        ];

        if ($write) {
            $out['body_params'] = self::strings($binding['body_params']);
        }

        $out['auth_guards'] = self::strings($binding['auth_guards'] ?? []);

        return new self($data['name'], $data['slug'], $data['description'], $schema, $out, $review, $kind, $confirm);
    }

    /**
     * A destructive tool (ADR 0015 §2): method = DELETE <=> kind = destructive <=> a destructive sign-off <=> a soft_delete
     * binding, with confirm = true, no body or query parameters, never forced, never carrying a write sign-off.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $binding
     * @param  ?array<string, mixed>  $review
     *
     * @throws ManifestInvalid
     */
    private static function destructiveFrom(array $data, array $binding, ?array $review, mixed $kind, bool $confirm): self
    {
        $soft = $binding['soft_delete'] ?? null;

        if ($binding['method'] !== 'DELETE' || $kind !== 'destructive' || $confirm !== true
            || $review === null || ! isset($review['destructive_signoff']) || isset($review['write_signoff'])
            || ($review['forced'] ?? false) !== false
            || ! is_array($soft) || ! is_string($soft['model'] ?? null) || $soft['model'] === '' || ! is_string($soft['param'] ?? null) || $soft['param'] === ''
            || ! is_string($soft['placeholder'] ?? null) || ! in_array($soft['placeholder'], self::strings($binding['path_params'] ?? []), true)
            || ! array_key_exists('body_params', $binding) || self::strings($binding['body_params']) !== [] || ! is_array($binding['body_params'])
            || self::strings($binding['query_params'] ?? []) !== [] || ($review['destructive_signoff']['model'] ?? null) !== $soft['model']) {
            throw new ManifestInvalid('Inconsistent destructive tool entry in manifest.');
        }

        $out = [
            'method' => 'DELETE',
            'uri' => $binding['uri'],
            'route_name' => is_string($binding['route_name'] ?? null) ? $binding['route_name'] : null,
            'action' => $binding['action'],
            'path_params' => self::strings($binding['path_params'] ?? []),
            'query_params' => [],
            'body_params' => [],
            'auth_guards' => self::strings($binding['auth_guards'] ?? []),
            'soft_delete' => ['model' => $soft['model'], 'param' => $soft['param'], 'placeholder' => $soft['placeholder']],
        ];

        return new self($data['name'], $data['slug'], $data['description'], $data['input_schema'], $out, $review, 'destructive', true);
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
        ];

        // Only writes and destructive tools carry these keys, so read tools serialise (and hash) exactly as in 1.4.
        if ($this->isWrite()) {
            $out['kind'] = $this->kind;
            $out['confirm'] = true;
        }

        $out['input_schema'] = $schema;
        $out['binding'] = $this->binding;

        if ($this->review !== null) {
            $out['review'] = $this->review;
        }

        return $out;
    }

    /**
     * Does a call go through the confirmation path (never directly executed)? True for writes AND destructive tools, so
     * every call site that keeps a write away from direct execution covers destructive tools too (ADR 0015 §2).
     */
    public function isWrite(): bool
    {
        return $this->kind === 'write' || $this->kind === 'destructive';
    }

    public function isDestructive(): bool
    {
        return $this->kind === 'destructive';
    }

    /**
     * Identity of everything the model and the user were shown for this tool (binding, schema,
     * description and the signed sign-off). A pending confirmation is bound to it.
     */
    public function hash(): string
    {
        return hash('sha256', Canonical::json($this->toArray()));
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

        if (array_key_exists('write_signoff', $review)) {
            $w = $review['write_signoff'];

            if (! is_array($w) || ! is_string($w['reason'] ?? null) || ! is_string($w['evidence_digest'] ?? null) || ! is_bool($w['tests'] ?? null)) {
                throw new ManifestInvalid('Malformed write sign-off in manifest.');
            }

            $out['write_signoff'] = ['reason' => $w['reason'], 'evidence_digest' => $w['evidence_digest'], 'tests' => $w['tests']];
        }

        if (array_key_exists('destructive_signoff', $review)) {
            $d = $review['destructive_signoff'];

            if (! is_array($d) || ! is_string($d['reason'] ?? null) || ! is_string($d['evidence_digest'] ?? null) || ! is_bool($d['tests'] ?? null)
                || ! is_string($d['model'] ?? null) || $d['model'] === '') {
                throw new ManifestInvalid('Malformed destructive sign-off in manifest.');
            }

            $out['destructive_signoff'] = ['reason' => $d['reason'], 'evidence_digest' => $d['evidence_digest'], 'tests' => $d['tests'], 'model' => $d['model']];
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
