<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

use Illuminate\Container\Container;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;

/**
 * The published tool registry (`manifest.json`). Immutable. Loading recomputes
 * the hash of the tools and refuses a manifest that was altered after
 * publication or that has an unknown schema version.
 */
final class ToolManifest
{
    public const SCHEMA_VERSION = 1;

    public const ALGO_HMAC = 'hmac-sha256';

    public const ALGO_PLAIN = 'sha256';

    /** @var array<string, self> */
    private static array $memo = [];

    /**
     * @param  array<string, mixed>  $report  {path, sha256, generated_at} of the source discovery report.
     * @param  list<ToolDefinition>  $tools
     * @param  list<array{slug: string, reason: string}>  $skipped
     */
    public function __construct(
        public int $schemaVersion,
        public string $generatedAt,
        public string $packageVersion,
        public array $report,
        public array $tools,
        public array $skipped,
        public string $manifestHash,
        public string $hashAlgo = self::ALGO_PLAIN,
    ) {}

    /**
     * The key manifests are signed with: the application key. null when it is
     * empty, in which case the (unkeyed) hash only detects accidents.
     */
    public static function configuredKey(): ?string
    {
        $key = Container::getInstance()->bound('config') ? Container::getInstance()->make('config')->get('app.key') : null;

        return is_string($key) && trim($key) !== '' ? $key : null;
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  list<ToolDefinition>  $tools
     * @param  list<array{slug: string, reason: string}>  $skipped
     */
    public static function create(string $generatedAt, string $packageVersion, array $report, array $tools, array $skipped, ?string $key = null): self
    {
        return new self(self::SCHEMA_VERSION, $generatedAt, $packageVersion, $report, $tools, $skipped, self::hashOf($tools, $key), $key === null ? self::ALGO_PLAIN : self::ALGO_HMAC);
    }

    /**
     * Hash of the canonical JSON (recursively key-sorted, compact) of the tools:
     * HMAC-SHA256 keyed with $key, or plain sha256 when there is no key.
     *
     * @param  list<ToolDefinition>  $tools
     */
    public static function hashOf(array $tools, ?string $key = null): string
    {
        $list = array_map(static fn (ToolDefinition $t): array => $t->toArray(), array_values($tools));
        $json = (string) json_encode(self::canonical($list), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $key === null ? hash('sha256', $json) : hash_hmac('sha256', $json, $key);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'generated_at' => $this->generatedAt,
            'package_version' => $this->packageVersion,
            'report' => $this->report,
            'hash_algo' => $this->hashAlgo,
            'manifest_hash' => $this->manifestHash,
            'tools' => array_map(static fn (ToolDefinition $t): array => $t->toArray(), $this->tools),
            'skipped' => $this->skipped,
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL;
    }

    public function tool(string $name): ?ToolDefinition
    {
        foreach ($this->tools as $tool) {
            if ($tool->name === $name) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * @throws ManifestInvalid
     */
    public static function fromJson(string $json, ?string $key = null): self
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ManifestInvalid('Tool manifest is not valid JSON.');
        }

        return self::fromArray(is_array($data) ? $data : [], $key);
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ManifestInvalid
     */
    public static function fromArray(array $data, ?string $key = null): self
    {
        if (($data['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            throw new ManifestInvalid('Unsupported tool manifest schema_version; republish with ai:publish-tools.');
        }

        if (! is_string($data['manifest_hash'] ?? null) || ! is_array($data['tools'] ?? null)) {
            throw new ManifestInvalid('Malformed tool manifest.');
        }

        $tools = [];
        $names = [];
        foreach ($data['tools'] as $entry) {
            if (! is_array($entry)) {
                throw new ManifestInvalid('Malformed tool entry in manifest.');
            }

            $tool = ToolDefinition::fromArray($entry);

            if (isset($names[$tool->name])) {
                throw new ManifestInvalid("Duplicate tool name '{$tool->name}' in manifest.");
            }

            $names[$tool->name] = true;
            $tools[] = $tool;
        }

        // With a key, ONLY a keyed hash is accepted: an attacker who can edit the file
        // can recompute a plain sha256, but not the HMAC.
        $algo = $data['hash_algo'] ?? self::ALGO_PLAIN;
        $expectedAlgo = $key === null ? self::ALGO_PLAIN : self::ALGO_HMAC;

        if ($algo !== $expectedAlgo) {
            throw new ManifestInvalid('Tool manifest was not signed with this application key; republish with ai:publish-tools.');
        }

        if (! hash_equals($data['manifest_hash'], self::hashOf($tools, $key))) {
            throw new ManifestInvalid('Tool manifest hash mismatch: the manifest was modified after publication. Republish with ai:publish-tools.');
        }

        $skipped = [];
        foreach (is_array($data['skipped'] ?? null) ? $data['skipped'] : [] as $s) {
            if (is_array($s) && is_string($s['slug'] ?? null) && is_string($s['reason'] ?? null)) {
                $skipped[] = ['slug' => $s['slug'], 'reason' => $s['reason']];
            }
        }

        return new self(
            self::SCHEMA_VERSION,
            (string) ($data['generated_at'] ?? ''),
            (string) ($data['package_version'] ?? ''),
            is_array($data['report'] ?? null) ? $data['report'] : [],
            $tools,
            $skipped,
            $data['manifest_hash'],
            $expectedAlgo,
        );
    }

    /**
     * Load and verify a manifest file. The parsed (immutable) result is
     * memoized per path + mtime + size, which is safe across Octane requests.
     *
     * @throws ManifestInvalid
     */
    public static function load(string $path, ?string $key = null): self
    {
        clearstatcache(true, $path);

        if (! is_file($path) || ($mtime = filemtime($path)) === false) {
            throw new ManifestInvalid('Tool manifest not found at '.$path.'; run ai:publish-tools.');
        }

        $cacheKey = $path.'|'.$mtime.'|'.(int) filesize($path).'|'.md5((string) $key);

        if (isset(self::$memo[$cacheKey])) {
            return self::$memo[$cacheKey];
        }

        $json = @file_get_contents($path);
        if ($json === false) {
            throw new ManifestInvalid('Tool manifest is unreadable: '.$path);
        }

        // Only the newest version of a path is worth keeping.
        foreach (array_keys(self::$memo) as $old) {
            if (str_starts_with($old, $path.'|')) {
                unset(self::$memo[$old]);
            }
        }

        return self::$memo[$cacheKey] = self::fromJson($json, $key);
    }

    /**
     * @param  mixed  $value
     * @return mixed
     */
    private static function canonical($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        $isList = $value === [] || array_keys($value) === range(0, count($value) - 1);
        $out = array_map([self::class, 'canonical'], $value);

        if (! $isList) {
            ksort($out);
        }

        return $out;
    }
}
