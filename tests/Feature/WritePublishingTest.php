<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Review\EvidenceDigest;
use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Review\OverrideSet;
use MohamedFayez\AiAssistant\Tests\WriteGatewayTestCase;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Publishing writes (ADR 0013 §1): three locks, all required. Discovery and publication run for real
 * against the GatewayShop write fixture.
 */
final class WritePublishingTest extends WriteGatewayTestCase
{
    private const UPDATE = 'shop_write.update';

    private const CREATE = 'shop_write.create';

    /**
     * @return array<string, mixed>
     */
    private function tool(string $slug): array
    {
        $tool = $this->toolsBySlug()[$slug] ?? null;
        self::assertNotNull($tool, $slug.' must be published');

        return $tool;
    }

    // ------------------------------------------------------ writes off = 1.4

    public function test_with_writes_off_the_published_tools_are_the_1_4_golden_tools(): void
    {
        $golden = json_decode((string) file_get_contents($this->gatewayShopPath().'/golden/manifest.json'), true);
        $manifest = ToolManifest::load($this->manifestPath(), ToolManifest::configuredKey());
        $actual = json_decode((string) json_encode($manifest->toArray()['tools']), true);

        self::assertSame($golden['tools'], $actual);

        // Every operation of the golden skipped list is skipped for the same reason; the write routes only add entries.
        $skipped = $this->skipped();
        foreach ($golden['skipped'] as $entry) {
            self::assertSame($entry['reason'], $skipped[$entry['slug']]);
        }
        self::assertSame('kind=write', $skipped[self::UPDATE]);
        self::assertArrayNotHasKey('review_findings', $this->manifestArray());

        foreach ($manifest->tools as $tool) {
            self::assertFalse($tool->isWrite());
            self::assertArrayNotHasKey('kind', $tool->toArray());
            self::assertArrayNotHasKey('confirm', $tool->toArray());
            self::assertArrayNotHasKey('body_params', $tool->binding);
        }
    }

    public function test_writes_on_without_a_sign_off_publishes_exactly_the_same_manifest(): void
    {
        $before = (string) file_get_contents($this->manifestPath());
        $this->allowWrites();

        self::assertSame(0, $this->publish());
        self::assertSame($before, (string) file_get_contents($this->manifestPath()));
        self::assertSame('kind=write', $this->skipped()[self::UPDATE]);
    }

    public function test_a_sign_off_with_writes_off_is_skipped_with_a_write_refused_finding(): void
    {
        $this->writeOverrides([self::UPDATE => $this->signoff(self::UPDATE)]);

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::UPDATE, $this->toolsBySlug());
        self::assertSame('kind=write', $this->skipped()[self::UPDATE]);
        self::assertSame('write_refused', $this->findingsNow()[self::UPDATE]['status']);
        self::assertSame('tools.allow_writes is off', $this->findingsNow()[self::UPDATE]['detail']);
    }

    // ------------------------------------------------------------- publishing

    public function test_a_signed_off_write_without_tests_is_published_with_the_signed_write_entries(): void
    {
        $this->publishSignedOff(self::UPDATE);
        $tool = $this->tool(self::UPDATE);

        self::assertSame('write', $tool['kind']);
        self::assertTrue($tool['confirm']);
        self::assertSame('PATCH', $tool['binding']['method']);
        self::assertSame('shop/orders/{order}', $tool['binding']['uri']);
        self::assertSame(['order'], $tool['binding']['path_params']);
        self::assertSame([], $tool['binding']['query_params']);
        self::assertSame(['note', 'status'], $tool['binding']['body_params']);
        self::assertSame(['order'], $tool['input_schema']['required']);
        self::assertFalse($tool['input_schema']['additionalProperties']);
        self::assertStringContainsString('Changes data: proposes PATCH shop/orders/{order}; runs only after the user confirms.', $tool['description']);

        self::assertSame('developer_modified', $tool['review']['source']);
        self::assertSame(['write_signoff'], $tool['review']['fields']);
        self::assertFalse($tool['review']['forced']);
        self::assertFalse($tool['review']['write_signoff']['tests']);
        self::assertSame($this->signoff(self::UPDATE)['write_signoff']['evidence_digest'], $tool['review']['write_signoff']['evidence_digest']);
        self::assertSame('Reviewed by the shop team: the policy checks ownership.', $tool['review']['write_signoff']['reason']);

        // It loads back through the signed manifest and is a write.
        $loaded = ToolManifest::load($this->manifestPath(), ToolManifest::configuredKey())->tool($tool['name']);
        self::assertNotNull($loaded);
        self::assertTrue($loaded->isWrite());
        self::assertSame(64, strlen($loaded->hash()));
    }

    public function test_a_signed_off_write_with_tests_records_tests_true(): void
    {
        $this->publishSignedOff(self::CREATE);

        self::assertTrue($this->tool(self::CREATE)['review']['write_signoff']['tests']);
        self::assertSame(['total', 'note'], $this->tool(self::CREATE)['binding']['body_params']);
    }

    public function test_an_api_write_under_a_token_guard_is_publishable(): void
    {
        $this->publishSignedOff('api_shop_order.create');

        self::assertSame(['token'], $this->tool('api_shop_order.create')['binding']['auth_guards']);
    }

    public function test_reads_are_unchanged_when_writes_are_published(): void
    {
        $reads = array_filter($this->toolsBySlug(), static fn (array $t): bool => ($t['kind'] ?? 'read') === 'read');
        $this->publishSignedOff(self::UPDATE);

        foreach ($reads as $slug => $tool) {
            self::assertSame($tool, $this->toolsBySlug()[$slug]);
        }
    }

    public function test_tools_exclude_and_disable_apply_to_writes(): void
    {
        $this->publishSignedOff(self::UPDATE);
        config()->set('ai-assistant.tools.exclude', [self::UPDATE]);
        self::assertSame(0, $this->publish());

        self::assertSame('excluded by tools.exclude', $this->skipped()[self::UPDATE]);

        config()->set('ai-assistant.tools.exclude', []);
        self::assertSame(0, $this->review('disable', self::UPDATE));
        self::assertSame(0, $this->publish());
        // Revoking the sign-off is the whole disable: no override is left behind, so --strict stays green.
        self::assertSame('kind=write', $this->skipped()[self::UPDATE]);
        self::assertArrayNotHasKey(self::UPDATE, json_decode((string) file_get_contents($this->overridesPath()), true)['overrides']);
        self::assertSame(0, $this->publish(['--strict' => true]));
    }

    // ------------------------------------------------------ what never publishes

    /**
     * @return array<string, array{0: string, 1: ?callable, 2: string, 3: string}> slug, edit of the report op, finding status, detail fragment
     */
    public static function refusedCases(): array
    {
        return [
            'mixed-verb route' => ['shop_write.mixed', null, 'stale', 'mixed-verb write route'],
            'unbindable bulk' => ['shop_write.bulk', null, 'stale', 'required input cannot be expressed: items'],
            'no authorization' => ['shop_write.feedback', null, 'write_refused', 'No strong in-code authorization'],
            'destructive' => ['order.delete', null, 'write_refused', 'kind=destructive'],
            'unknown kind' => [self::UPDATE, static fn (array $op): array => ['kind' => 'unknown'] + $op, 'write_refused', 'kind=unknown'],
            'conflicted' => [self::UPDATE, static fn (array $op): array => ['has_conflict' => true] + $op, 'write_refused', 'unresolved discovery conflict'],
            'cross owner unchecked' => [self::UPDATE, static function (array $op): array {
                $op['dynamic'] = ['flags' => ['cross_owner_unchecked']];

                return $op;
            }, 'write_refused', 'non-owner'],
            'reworded unknown reason' => [self::UPDATE, static function (array $op): array {
                $op['eligibility']['write_reasons'][] = 'Some reason a future version added.';

                return $op;
            }, 'write_refused', 'Some reason a future version added.'],
        ];
    }

    /** @dataProvider refusedCases */
    #[DataProvider('refusedCases')]
    public function test_a_hand_written_sign_off_never_publishes_a_refused_operation(string $slug, ?callable $edit, string $status, string $detail): void
    {
        // The sign-off is pinned to what the operation looks like when it is written (or, for ops that do not bind, hand-built).
        $entry = $slug === 'shop_write.mixed' || $slug === 'shop_write.bulk' || $slug === 'order.delete'
            ? $this->handSignoff($slug)
            : $this->signoff($slug);

        if ($edit !== null) {
            $this->editOp($slug, $edit);
        }

        $this->writeOverrides([$slug => $entry]);
        $this->allowWrites();

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey($slug, $this->toolsBySlug());
        self::assertArrayHasKey($slug, $this->skipped());
        $found = array_values(array_filter($this->manager()->publish($this->actor(), true)->findings, static fn ($f): bool => $f->slug === $slug && $f->status === $status));
        self::assertNotSame([], $found, 'expected a '.$status.' finding');
        self::assertStringContainsString($detail, $found[0]->detail);
    }

    /**
     * A sign-off for an operation that cannot be bound as a write: pinned to an arbitrary fingerprint.
     *
     * @return array<string, mixed>
     */
    private function handSignoff(string $slug): array
    {
        $op = $this->op($slug);
        $entry = $op['entry_points'][0];

        return [
            'write_signoff' => ['reason' => 'Hand written sign-off that must never publish.', 'evidence_digest' => (new EvidenceDigest)->ofWrite($op)],
            'fingerprint' => [
                'method' => 'POST', 'uri' => $entry['uri'], 'route_name' => $entry['name'], 'action' => $entry['controller_class'].'@'.$entry['controller_method'],
                'auth_guards' => [], 'path_params' => [], 'query_params' => [], 'body_params' => [],
            ],
        ];
    }

    public function test_a_sign_off_on_a_read_operation_is_flagged_and_never_makes_it_a_write(): void
    {
        $entry = $this->signoff(self::UPDATE);
        $this->writeOverrides(['order.list' => $entry]);
        $this->allowWrites();

        self::assertSame(0, $this->publish());
        $statuses = array_map(static fn ($f): string => $f->status, array_filter($this->manager()->publish($this->actor(), true)->findings, static fn ($f): bool => $f->slug === 'order.list'));
        self::assertContains('write_refused', $statuses);
        self::assertSame('read', $this->toolsBySlug()['order.list']['kind'] ?? 'read');
    }

    public function test_an_unsigned_manifest_never_publishes_a_write(): void
    {
        config()->set('app.key', '');
        $this->writeOverrides([self::UPDATE => $this->signoff(self::UPDATE)]);
        $this->allowWrites();

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::UPDATE, $this->toolsBySlug());
        self::assertSame('the manifest is not signed (app.key is empty)', $this->findingsNow()[self::UPDATE]['detail']);
    }

    public function test_force_enable_cannot_be_combined_with_a_write_sign_off(): void
    {
        $entry = $this->signoff(self::UPDATE) + ['force_enable' => ['reason' => 'A reason that is long enough to pass.', 'evidence_digest' => $this->digest('order.get')]];

        $this->expectException(InvalidOverrides::class);
        $this->expectExceptionMessage('cannot be combined with "force_enable"');
        OverrideSet::fromArray(['schema_version' => 1, 'overrides' => [self::UPDATE => $entry]]);
    }

    public function test_enabled_false_cannot_be_combined_with_a_write_sign_off(): void
    {
        $this->expectException(InvalidOverrides::class);
        $this->expectExceptionMessage('cannot be combined with "enabled": false');
        OverrideSet::fromArray(['schema_version' => 1, 'overrides' => [self::UPDATE => $this->signoff(self::UPDATE) + ['enabled' => false]]]);
    }

    // ------------------------------------------------------------------ stale

    public function test_a_changed_pinned_route_or_schema_suspends_the_sign_off(): void
    {
        foreach ([
            'method' => static function (array $fp): array {
                $fp['method'] = 'PUT';

                return $fp;
            },
            'action' => static function (array $fp): array {
                $fp['action'] = 'Other\\Controller@update';

                return $fp;
            },
            'schema' => static function (array $fp): array {
                $fp['schema_hash'] = str_repeat('0', 64);

                return $fp;
            },
            'body params' => static function (array $fp): array {
                $fp['body_params'] = [['name' => 'note', 'required' => false, 'type' => 'string']];

                return $fp;
            },
        ] as $label => $change) {
            $entry = $this->signoff(self::UPDATE);
            $entry['fingerprint'] = $change($entry['fingerprint']);
            $this->writeOverrides([self::UPDATE => $entry]);
            $this->allowWrites();

            self::assertSame(0, $this->publish(), $label);
            self::assertArrayNotHasKey(self::UPDATE, $this->toolsBySlug(), $label);
            self::assertStringStartsWith('override needs review: ', $this->skipped()[self::UPDATE], $label);
            self::assertSame('stale', $this->findingsNow()[self::UPDATE]['status'], $label);
            // --strict fails on it.
            self::assertSame(1, $this->publish(['--strict' => true]), $label);
        }
    }

    /**
     * @return array<string, array{0: callable}>
     */
    public static function staleEvidenceCases(): array
    {
        return [
            'authorization' => [static function (array $op): array {
                foreach ($op['evidence'] as $i => $e) {
                    if ($e['category'] === 'authorization') {
                        $op['evidence'][$i]['statement'] .= ' (changed)';
                    }
                }

                return $op;
            }],
            'ownership' => [static function (array $op): array {
                foreach ($op['evidence'] as $i => $e) {
                    if ($e['category'] === 'ownership') {
                        $op['evidence'][$i]['strength'] = 'weak_inference';
                    }
                }

                return $op;
            }],
            'runtime flag' => [static function (array $op): array {
                $op['dynamic'] = ['flags' => ['some_new_flag']];

                return $op;
            }],
        ];
    }

    /** @dataProvider staleEvidenceCases */
    #[DataProvider('staleEvidenceCases')]
    public function test_changed_authorization_or_ownership_evidence_or_a_new_runtime_flag_suspends_the_sign_off(callable $edit): void
    {
        $this->writeOverrides([self::UPDATE => $this->signoff(self::UPDATE)]);
        $this->allowWrites();
        $this->editOp(self::UPDATE, $edit);

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::UPDATE, $this->toolsBySlug());
        self::assertStringContainsString('evidence digest changed', $this->skipped()[self::UPDATE]);
        self::assertSame(1, $this->publish(['--strict' => true]));
    }

    public function test_changing_the_tests_never_makes_the_sign_off_stale(): void
    {
        $this->writeOverrides([self::UPDATE => $this->signoff(self::UPDATE)]);
        $this->allowWrites();

        // The operation gains test coverage: write_ok flips to true, the sign-off stays fresh.
        $this->editOp(self::UPDATE, static function (array $op): array {
            $op['eligibility']['write_ok'] = true;
            $op['eligibility']['write_reasons'] = ['Write with ownership, authorization, tests, and no conflicts (still requires human sign-off before exposure).'];

            return $op;
        });

        self::assertSame(0, $this->publish());
        self::assertTrue($this->tool(self::UPDATE)['review']['write_signoff']['tests']);
        self::assertArrayNotHasKey(self::UPDATE, $this->findingsNow());

        // And back to the weak-tests sentence.
        $this->editOp(self::UPDATE, static function (array $op): array {
            $op['eligibility']['write_ok'] = false;
            $op['eligibility']['write_reasons'] = ['Test evidence is only a class reference (weak) — no test calls the route, URI or action.'];

            return $op;
        });

        self::assertSame(0, $this->publish());
        self::assertFalse($this->tool(self::UPDATE)['review']['write_signoff']['tests']);
    }

    // ----------------------------------------------------------------- tamper

    /**
     * @return array<string, array{0: callable}>
     */
    public static function tamperCases(): array
    {
        return [
            'drop confirm' => [static function (array $t): array {
                unset($t['confirm']);

                return $t;
            }],
            'confirm false' => [static function (array $t): array {
                $t['confirm'] = false;

                return $t;
            }],
            'method GET' => [static function (array $t): array {
                $t['binding']['method'] = 'GET';

                return $t;
            }],
            'method DELETE' => [static function (array $t): array {
                $t['binding']['method'] = 'DELETE';

                return $t;
            }],
            'drop kind' => [static function (array $t): array {
                unset($t['kind']);

                return $t;
            }],
            'edit body_params' => [static function (array $t): array {
                $t['binding']['body_params'][] = 'secret';

                return $t;
            }],
            'remove sign-off' => [static function (array $t): array {
                unset($t['review']);

                return $t;
            }],
            'edit tests flag' => [static function (array $t): array {
                $t['review']['write_signoff']['tests'] = true;

                return $t;
            }],
            'body_params on a read' => [static function (array $t): array {
                $t['kind'] = 'read';

                return $t;
            }],
        ];
    }

    /** @dataProvider tamperCases */
    #[DataProvider('tamperCases')]
    public function test_tampering_with_a_write_tool_entry_is_refused_at_load(callable $tamper): void
    {
        $this->publishSignedOff(self::UPDATE);
        $data = $this->manifestArray();

        foreach ($data['tools'] as $i => $t) {
            if ($t['slug'] === self::UPDATE) {
                $data['tools'][$i] = $tamper($t);
            }
        }

        file_put_contents($this->manifestPath(), json_encode($data));

        $this->expectException(ManifestInvalid::class);
        ToolManifest::load($this->manifestPath(), ToolManifest::configuredKey());
    }

    public function test_a_write_in_an_unkeyed_manifest_is_refused_at_load(): void
    {
        $this->publishSignedOff(self::UPDATE);

        $this->expectException(ManifestInvalid::class);
        // The attacker recomputes a plain sha256; without the application key the manifest may not hold a write.
        $data = $this->manifestArray();
        $data['hash_algo'] = 'sha256';
        $data['manifest_hash'] = ToolManifest::hashOf(ToolManifest::fromJson((string) file_get_contents($this->manifestPath()), ToolManifest::configuredKey())->tools, null);
        ToolManifest::fromJson((string) json_encode($data), null);
    }

    // --------------------------------------------------------------- registry

    public function test_the_registry_shows_writes_only_with_the_switch_a_signed_manifest_and_a_usable_store(): void
    {
        $this->publishSignedOff(self::UPDATE);
        $name = $this->tool(self::UPDATE)['name'];
        $path = $this->manifestPath();
        $key = ToolManifest::configuredKey();
        $usable = static fn (): bool => true;

        $registry = fn (bool $allow, ?string $key, ?\Closure $store): ToolRegistry => new ToolRegistry($path, [], $key, true, $allow, $store);

        self::assertNotNull($registry(true, $key, $usable)->find($name));
        self::assertNull($registry(false, $key, $usable)->find($name), 'allow_writes off');
        self::assertNull($registry(true, $key, static fn (): bool => false)->find($name), 'store unusable');
        self::assertNull($registry(true, $key, null)->find($name), 'no store check');

        // Reads stay visible whatever the write switches say, and never call the store check.
        $called = false;
        $reads = $registry(false, $key, static function () use (&$called): bool {
            $called = true;

            return true;
        })->all();
        self::assertFalse($called);
        self::assertNotSame([], $reads);

        // The container binding resolves the store lazily and, in testing, accepts the array store.
        $this->allowWrites();
        self::assertNotNull($this->app->make(ToolRegistry::class)->find($name));
        $this->allowWrites(false);
        self::assertNull($this->app->make(ToolRegistry::class)->find($name));
        $this->allowWrites();
        config()->set('cache.stores.nothing', ['driver' => 'null']);
        config()->set('ai-assistant.confirmations.store', 'nothing');
        self::assertNull($this->app->make(ToolRegistry::class)->find($name));
    }

    public function test_a_read_only_install_never_resolves_the_cache_store(): void
    {
        $this->app->instance('cache', new class
        {
            public function __call(string $method, array $args)
            {
                throw new \LogicException('the cache must not be touched when writes are off');
            }
        });
        $this->app->forgetInstance(ToolRegistry::class);

        self::assertNotSame([], $this->app->make(ToolRegistry::class)->all());
    }

    public function test_tools_exclude_hides_a_published_write_at_runtime(): void
    {
        $this->publishSignedOff(self::UPDATE);
        $name = $this->tool(self::UPDATE)['name'];
        config()->set('ai-assistant.tools.exclude', ['shop_write.*']);

        self::assertNull($this->app->make(ToolRegistry::class)->find($name));
    }

    // --------------------------------------------------------------- rollback

    public function test_rollback_drops_a_write_whose_sign_off_was_revoked(): void
    {
        $this->publishSignedOff(self::UPDATE);
        self::assertSame(0, $this->review('disable', self::UPDATE));
        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::UPDATE, $this->toolsBySlug());

        // v2 holds the write (v1 = reads only), v3 dropped it.
        $versions = array_map(static fn ($v): int => $v->number, $this->manager()->versions());
        $withWrite = max(array_filter($versions, fn (int $n): bool => $n > 1 && $n < max($versions)));

        try {
            $this->manager()->rollback($withWrite, $this->actor());
            self::fail('Expected the rollback to abort');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString(self::UPDATE, $e->getMessage());
            self::assertStringContainsString('no longer hold a fresh write sign-off', $e->getMessage());
        }

        $result = $this->manager()->rollback($withWrite, $this->actor(), true);
        self::assertSame(self::UPDATE, $result->dropped[0]['slug']);
        self::assertArrayNotHasKey(self::UPDATE, $this->toolsBySlug());
    }

    public function test_rollback_keeps_a_write_whose_sign_off_is_still_fresh(): void
    {
        $this->publishSignedOff(self::UPDATE);
        $published = max(array_map(static fn ($v): int => $v->number, $this->manager()->versions()));
        // An unrelated change publishes another version.
        config()->set('ai-assistant.tools.exclude', ['order.list']);
        self::assertSame(0, $this->publish());
        config()->set('ai-assistant.tools.exclude', []);

        $result = $this->manager()->rollback($published, $this->actor());

        self::assertSame([], $result->dropped);
        self::assertArrayHasKey(self::UPDATE, $this->toolsBySlug());
    }

    public function test_rollback_drops_a_write_when_writes_are_switched_off(): void
    {
        $this->publishSignedOff(self::UPDATE);
        $published = max(array_map(static fn ($v): int => $v->number, $this->manager()->versions()));
        config()->set('ai-assistant.tools.exclude', ['order.list']);
        self::assertSame(0, $this->publish());
        config()->set('ai-assistant.tools.exclude', []);
        $this->allowWrites(false);

        $result = $this->manager()->rollback($published, $this->actor(), true);

        self::assertSame('writes are disabled (tools.allow_writes or app.key)', $result->dropped[0]['reason']);
    }
}
