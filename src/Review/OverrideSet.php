<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;

/**
 * Strict, fail-closed parser/validator of overrides.json (schema_version 1)
 * and its canonical serialisation. Immutable.
 */
final class OverrideSet
{
    public const SCHEMA_VERSION = 1;

    private const KEYS = ['enabled', 'name', 'description', 'parameters', 'force_enable', 'write_signoff', 'destructive_signoff', 'fingerprint', 'reviewed_by', 'reviewed_at', 'note'];

    private const FINGERPRINT_KEYS = ['action', 'auth_guards', 'method', 'path_params', 'query_params', 'route_name', 'uri'];

    public const FINGERPRINT_OPTIONAL = ['middleware', 'schema_hash', 'body_params'];

    /**
     * @param  array<string, Override>  $overrides
     */
    private function __construct(private array $overrides, private ?string $sha256) {}

    public static function empty(): self
    {
        return new self([], null);
    }

    /**
     * @throws InvalidOverrides
     */
    public static function parse(string $json): self
    {
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidOverrides('overrides file is not valid JSON: '.$e->getMessage());
        }

        return self::fromArray(is_array($data) ? $data : [], hash('sha256', $json), is_array($data));
    }

    /**
     * @param  array<mixed>  $data
     *
     * @throws InvalidOverrides
     */
    public static function fromArray(array $data, ?string $sha256 = null, bool $isObject = true): self
    {
        if (! $isObject) {
            throw new InvalidOverrides('overrides file must contain a JSON object.');
        }

        foreach (array_keys($data) as $key) {
            if ($key !== 'schema_version' && $key !== 'overrides') {
                throw new InvalidOverrides('unknown top-level key "'.$key.'".');
            }
        }

        if (($data['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            throw new InvalidOverrides('unsupported or missing schema_version (expected '.self::SCHEMA_VERSION.').');
        }

        $entries = $data['overrides'] ?? [];
        if (! is_array($entries)) {
            throw new InvalidOverrides('"overrides" must be an object keyed by operation slug.');
        }

        $overrides = [];

        foreach ($entries as $slug => $entry) {
            $slug = (string) $slug;

            if ($slug === '' || str_contains($slug, '*')) {
                throw new InvalidOverrides('invalid operation slug "'.$slug.'" (empty, or a wildcard).');
            }

            if (! is_array($entry) || ($entry !== [] && array_keys($entry) === range(0, count($entry) - 1))) {
                throw new InvalidOverrides($slug.': an override must be an object.');
            }

            $override = new Override($slug, self::validate($slug, $entry));
            $overrides[$slug] = $override;

        }

        ksort($overrides);

        return new self($overrides, $sha256);
    }

    public function get(string $slug): ?Override
    {
        return $this->overrides[$slug] ?? null;
    }

    /**
     * @return array<string, Override>
     */
    public function all(): array
    {
        return $this->overrides;
    }

    public function isEmpty(): bool
    {
        return $this->overrides === [];
    }

    /**
     * sha256 of the file bytes this set was parsed from (null: no file / built in memory).
     */
    public function sha256(): ?string
    {
        return $this->sha256;
    }

    /**
     * @throws InvalidOverrides when the result would be invalid (e.g. a duplicate name)
     */
    public function with(Override $override): self
    {
        $all = $this->overrides;
        $all[$override->slug] = $override;

        return self::fromArray(self::arrayOf($all));
    }

    public function without(string $slug): self
    {
        $all = $this->overrides;
        unset($all[$slug]);

        return new self($all, null);
    }

    public function toJson(): string
    {
        $data = self::arrayOf($this->overrides);
        if ($data['overrides'] === []) {
            $data['overrides'] = new \stdClass;
        }

        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL;
    }

    /**
     * @param  array<string, Override>  $overrides
     * @return array{schema_version: int, overrides: array<string, array<string, mixed>>}
     */
    private static function arrayOf(array $overrides): array
    {
        ksort($overrides);
        $out = [];
        foreach ($overrides as $slug => $override) {
            $out[$slug] = $override->toArray();
        }

        return ['schema_version' => self::SCHEMA_VERSION, 'overrides' => $out];
    }

    /**
     * @param  array<string, mixed>  $e
     * @return array<string, mixed>
     */
    private static function validate(string $slug, array $e): array
    {
        $fail = static function (string $message) use ($slug): void {
            throw new InvalidOverrides($slug.': '.$message);
        };

        foreach (array_keys($e) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                $fail('unknown key "'.$key.'".');
            }

            if ($e[$key] === null) {
                $fail('"'.$key.'" must not be null.');
            }
        }

        if (isset($e['enabled']) && ! is_bool($e['enabled'])) {
            $fail('"enabled" must be true or false.');
        }

        if (isset($e['name']) && (! is_string($e['name']) || preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $e['name']) !== 1)) {
            $fail('"name" must match ^[a-zA-Z0-9_-]{1,64}$.');
        }

        if (isset($e['description'])) {
            $len = is_string($e['description']) ? mb_strlen($e['description']) : 0;
            if ($len < 1 || $len > 1024 || preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $e['description']) === 1) {
                $fail('"description" must be 1-1024 characters without control characters (newlines excepted).');
            }
        }

        foreach (['reviewed_by' => 200, 'reviewed_at' => 100, 'note' => 500] as $key => $max) {
            if (isset($e[$key]) && (! is_string($e[$key]) || mb_strlen($e[$key]) > $max)) {
                $fail('"'.$key.'" must be a string of at most '.$max.' characters.');
            }
        }

        $fingerprint = $e['fingerprint'] ?? null;
        if (array_key_exists('fingerprint', $e)) {
            self::validateFingerprint($fingerprint, $fail);
        }

        if (array_key_exists('parameters', $e)) {
            if (! is_array($e['parameters']) || $e['parameters'] === []) {
                $fail('"parameters" must be a non-empty object.');
            }

            if (! is_array($fingerprint)) {
                $fail('"parameters" requires a pinned "fingerprint".');
            }

            $known = array_merge(
                array_column((array) $fingerprint['path_params'], 'name'),
                array_column((array) $fingerprint['query_params'], 'name'),
                array_column((array) ($fingerprint['body_params'] ?? []), 'name'),
            );

            foreach ($e['parameters'] as $name => $p) {
                if (! in_array((string) $name, $known, true)) {
                    $fail('parameter "'.$name.'" is not in the pinned fingerprint.');
                }

                if (! is_array($p) || array_keys($p) !== ['description'] || ! is_string($p['description'])
                    || mb_strlen($p['description']) < 1 || mb_strlen($p['description']) > 300
                    || preg_match('/[\x00-\x1F\x7F]/', $p['description']) === 1) {
                    $fail('parameter "'.$name.'" needs only a "description" of 1-300 characters without control characters.');
                }
            }
        }

        if (array_key_exists('force_enable', $e)) {
            $f = $e['force_enable'];

            if (! is_array($f) || array_diff(array_keys($f), ['reason', 'evidence_digest']) !== []
                || ! is_string($f['reason'] ?? null) || mb_strlen(trim($f['reason'])) < 20
                || ! is_string($f['evidence_digest'] ?? null) || preg_match('/^sha256:[0-9a-f]{64}$/', $f['evidence_digest']) !== 1) {
                $fail('"force_enable" needs a "reason" of at least 20 characters and an "evidence_digest" (sha256:<64 hex>).');
            }

            if (! is_array($fingerprint)) {
                $fail('"force_enable" requires a pinned "fingerprint".');
            }

            if (($e['enabled'] ?? null) === false) {
                $fail('"force_enable" cannot be combined with "enabled": false.');
            }
        }

        if (array_key_exists('write_signoff', $e)) {
            $w = $e['write_signoff'];

            if (! is_array($w) || array_diff(array_keys($w), ['reason', 'evidence_digest']) !== []
                || ! is_string($w['reason'] ?? null) || mb_strlen(trim($w['reason'])) < 20 || mb_strlen($w['reason']) > 500
                || preg_match('/[\x00-\x1F\x7F]/', $w['reason']) === 1
                || ! is_string($w['evidence_digest'] ?? null) || preg_match('/^sha256:[0-9a-f]{64}$/', $w['evidence_digest']) !== 1) {
                $fail('"write_signoff" needs a "reason" of 20-500 characters without control characters and an "evidence_digest" (sha256:<64 hex>).');
            }

            if (! is_array($fingerprint) || ! isset($fingerprint['body_params'])) {
                $fail('"write_signoff" requires a pinned write "fingerprint" (with body_params).');
            }

            if (array_key_exists('force_enable', $e)) {
                $fail('"write_signoff" cannot be combined with "force_enable".');
            }

            if (($e['enabled'] ?? null) === false) {
                $fail('"write_signoff" cannot be combined with "enabled": false.');
            }
        }

        if (array_key_exists('destructive_signoff', $e)) {
            $d = $e['destructive_signoff'];

            if (! is_array($d) || array_diff(array_keys($d), ['reason', 'evidence_digest', 'model']) !== []
                || ! is_string($d['reason'] ?? null) || mb_strlen(trim($d['reason'])) < 20 || mb_strlen($d['reason']) > 500
                || preg_match('/[\x00-\x1F\x7F]/', $d['reason']) === 1
                || ! is_string($d['evidence_digest'] ?? null) || preg_match('/^sha256:[0-9a-f]{64}$/', $d['evidence_digest']) !== 1
                || ! is_string($d['model'] ?? null) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $d['model']) !== 1) {
                $fail('"destructive_signoff" needs a "reason" of 20-500 characters without control characters, an "evidence_digest" (sha256:<64 hex>) and a "model" class name.');
            }

            if (! is_array($fingerprint) || ! isset($fingerprint['body_params'])) {
                $fail('"destructive_signoff" requires a pinned destructive "fingerprint" (with body_params).');
            }

            if (array_key_exists('force_enable', $e) || array_key_exists('write_signoff', $e)) {
                $fail('"destructive_signoff" cannot be combined with "force_enable" or "write_signoff".');
            }

            if (($e['enabled'] ?? null) === false) {
                $fail('"destructive_signoff" cannot be combined with "enabled": false.');
            }
        }

        return $e;
    }

    /**
     * @param  array<mixed>  $f
     */
    private static function fingerprintKeysOk(array $f): bool
    {
        $keys = self::keys($f);

        return array_diff(self::FINGERPRINT_KEYS, $keys) === [] && array_diff($keys, self::FINGERPRINT_KEYS, self::FINGERPRINT_OPTIONAL) === [];
    }

    /**
     * @param  array<mixed>  $a
     * @return list<string>
     */
    private static function keys(array $a): array
    {
        $keys = array_map('strval', array_keys($a));
        sort($keys);

        return $keys;
    }

    /**
     * @param  mixed  $f
     */
    private static function validateFingerprint($f, callable $fail): void
    {
        $ok = is_array($f) && self::fingerprintKeysOk($f)
            && is_string($f['method']) && is_string($f['uri']) && is_string($f['action'])
            && ($f['route_name'] === null || is_string($f['route_name']))
            && is_array($f['auth_guards']) && array_filter($f['auth_guards'], 'is_string') === $f['auth_guards']
            && is_array($f['path_params']) && is_array($f['query_params'])
            && (! isset($f['middleware']) || (is_array($f['middleware']) && array_filter($f['middleware'], 'is_string') === $f['middleware']))
            && (! isset($f['schema_hash']) || is_string($f['schema_hash']))
            && (! isset($f['body_params']) || is_array($f['body_params']));

        if ($ok) {
            foreach ($f['path_params'] as $p) {
                $ok = $ok && is_array($p) && self::keys($p) === ['name', 'optional', 'pattern', 'type']
                    && is_string($p['name']) && is_bool($p['optional']) && is_string($p['type'])
                    && ($p['pattern'] === null || is_string($p['pattern']));
            }

            foreach ($f['query_params'] as $p) {
                $ok = $ok && is_array($p) && self::keys($p) === ['name', 'required', 'type']
                    && is_string($p['name']) && is_bool($p['required']) && is_string($p['type']);
            }
        }

        if ($ok && isset($f['body_params'])) {
            foreach ($f['body_params'] as $p) {
                $ok = $ok && is_array($p) && self::keys($p) === ['name', 'required', 'type']
                    && is_string($p['name']) && is_bool($p['required']) && is_string($p['type']);
            }
        }

        if (! $ok) {
            $fail('"fingerprint" is malformed.');
        }
    }
}
