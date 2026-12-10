<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use MohamedFayez\AiAssistant\Review\OverrideSet;
use MohamedFayez\AiAssistant\Tests\ReviewTestCase;
use MohamedFayez\AiAssistant\Tools\ManifestPublisher;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * 1.1 compatibility: with no overrides nothing the model or the signature
 * sees changes, and a manifest signed by 1.1 still verifies.
 */
final class ReviewCompatibilityTest extends ReviewTestCase
{
    private function key(): string
    {
        return (string) ToolManifest::configuredKey();
    }

    public function test_a_manifest_signed_by_1_1_still_loads_and_verifies(): void
    {
        // Written out by hand exactly as 1.1 produced it (no review/version keys),
        // signed with an independent re-implementation of the 1.1 hash.
        $tool = [
            'name' => 'order_get', 'slug' => 'order.get', 'description' => 'Show an order. Read-only. Returns JSON from GET orders/{order}.',
            'input_schema' => ['type' => 'object', 'properties' => ['order' => ['type' => 'integer', 'pattern' => '^(?:[0-9]+)$']], 'required' => ['order'], 'additionalProperties' => false],
            'binding' => ['method' => 'GET', 'uri' => 'orders/{order}', 'route_name' => 'orders.show', 'action' => 'App\\OrderController@show', 'path_params' => ['order'], 'query_params' => [], 'auth_guards' => []],
        ];
        $sorted = $tool;
        ksort($sorted);
        ksort($sorted['input_schema']);
        ksort($sorted['binding']);
        ksort($sorted['input_schema']['properties']['order']);
        $hash = hash_hmac('sha256', (string) json_encode([$sorted], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $this->key());

        $json = (string) json_encode([
            'schema_version' => 1, 'generated_at' => '2026-12-01T00:00:00Z', 'package_version' => 'v1.1.0',
            'report' => ['path' => 'r.json', 'sha256' => 'abc', 'generated_at' => ''],
            'hash_algo' => 'hmac-sha256', 'manifest_hash' => $hash, 'tools' => [$tool], 'skipped' => [],
        ]);

        $manifest = ToolManifest::fromJson($json, $this->key());

        self::assertSame($hash, $manifest->manifestHash);
        self::assertSame('order_get', $manifest->tools[0]->name);
        self::assertNull($manifest->tools[0]->review);
        self::assertNull($manifest->version);
        self::assertSame($hash, ToolManifest::hashOf($manifest->tools, $this->key()));
        // A tool without a review block serialises exactly as in 1.1.
        self::assertSame(array_keys($tool), array_keys($manifest->tools[0]->toArray()));
        // And a pure 1.1 manifest re-serialises without any 1.2 key.
        self::assertSame(['schema_version', 'generated_at', 'package_version', 'report', 'hash_algo', 'manifest_hash', 'tools', 'skipped'], array_keys($manifest->toArray()));
    }

    public function test_a_review_block_changes_the_signature(): void
    {
        $plain = new ToolDefinition('a', 'a', 'd', ['type' => 'object'], ['method' => 'GET', 'uri' => 'a', 'route_name' => null, 'action' => 'A@a', 'path_params' => [], 'query_params' => [], 'auth_guards' => []]);
        $forced = new ToolDefinition('a', 'a', 'd', ['type' => 'object'], $plain->binding, ['source' => 'developer_modified', 'fields' => ['force_enable'], 'forced' => true]);

        self::assertNotSame(ToolManifest::hashOf([$plain], $this->key()), ToolManifest::hashOf([$forced], $this->key()));
    }

    public function test_publishing_without_an_overrides_file_is_identical_to_publishing_with_none(): void
    {
        $report = $this->report();
        $publisher = new ManifestPublisher($this->app['router'], (array) config('ai-assistant.tools'), 'v', $this->key());

        $none = $publisher->publish($report, 'r', 's', 'now');
        $empty = $publisher->publish($report, 'r', 's', 'now', OverrideSet::empty());

        self::assertSame($none->toJson(), $empty->toJson());
        self::assertSame($none->manifestHash, $this->toolsHash());
        self::assertFileDoesNotExist($this->overridesPath());
        self::assertArrayNotHasKey('overrides', $this->manifestArray());
        self::assertArrayNotHasKey('review_findings', $this->manifestArray());

        foreach ($this->manifestArray()['tools'] as $tool) {
            self::assertArrayNotHasKey('review', $tool);
        }
    }

    public function test_the_1_1_skip_reasons_are_unchanged_without_overrides(): void
    {
        config()->set('ai-assistant.tools.exclude', ['order.everyone', 'order.create']);
        self::assertSame(0, $this->publish());

        // 1.1 order: kind, read_ok, conflict, exclude, ... (an excluded non-read_ok op is "not read_ok").
        self::assertSame('not read_ok', $this->skipped()['order.everyone']);
        self::assertSame('kind=write', $this->skipped()['order.create']);
    }

    private function toolsHash(): string
    {
        return $this->manifestArray()['manifest_hash'];
    }

    public function test_the_manifest_signature_does_not_cover_or_depend_on_the_version_metadata(): void
    {
        $before = $this->toolsHash();
        $manifest = ToolManifest::load($this->manifestPath(), $this->key());

        self::assertSame($before, $manifest->withVersion(99, 98, 1)->manifestHash);
        self::assertSame($before, ToolManifest::hashOf($manifest->tools, $this->key()));
    }
}
