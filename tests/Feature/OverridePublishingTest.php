<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Tests\ReviewTestCase;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Overrides can only narrow, rename and re-describe, plus force-enable a plain
 * GET read under every gate. These are the trap tests of ADR 0010.
 */
final class OverridePublishingTest extends ReviewTestCase
{
    // ----------------------------------------------------- smuggling traps

    /**
     * @return array<string, array{0: string, 1: callable, 2: string}>
     */
    public static function smuggleCases(): array
    {
        return [
            'write' => ['order.create', static fn (array $op): array => $op, 'kind=write'],
            'destructive' => ['order.delete', static fn (array $op): array => $op, 'kind=destructive'],
            'unknown' => ['order.everyone', static fn (array $op): array => ['kind' => 'unknown'] + $op, 'kind=unknown'],
            'conflicted' => ['order.everyone', static fn (array $op): array => ['has_conflict' => true] + $op, 'force refused: conflicted'],
            'post only' => ['order.everyone', static function (array $op): array {
                $op['entry_points'][0]['http_methods'] = ['POST'];

                return $op;
            }, 'no GET entry point'],
            'closure' => ['order.everyone', static function (array $op): array {
                $op['entry_points'][0]['is_closure'] = true;

                return $op;
            }, 'closure entry point'],
            'package internal' => ['order.everyone', static function (array $op): array {
                $op['entry_points'][0]['controller_class'] = 'MohamedFayez\\AiAssistant\\Http\\Controllers\\ChatController';

                return $op;
            }, 'package-internal route'],
        ];
    }

    /** @dataProvider smuggleCases */
    #[DataProvider('smuggleCases')]
    public function test_a_hand_crafted_fresh_force_never_publishes_a_write_non_get_closure_package_or_conflicted_op(string $slug, callable $edit, string $reason): void
    {
        $this->editOp($slug, $edit);
        $force = [
            'force_enable' => ['reason' => 'A reason that is long enough to pass.', 'evidence_digest' => $this->digest($slug)],
            'fingerprint' => $this->fp('order.get'),
            'enabled' => null,
        ];
        unset($force['enabled']);
        $this->writeOverrides([$slug => $force]);

        self::assertSame(0, $this->publish());

        self::assertArrayNotHasKey($slug, $this->toolsBySlug());
        self::assertSame($reason, $this->skipped()[$slug]);
    }

    public function test_enabled_true_also_cannot_publish_a_non_read_ok_read(): void
    {
        $this->writeOverrides(['order.everyone' => ['enabled' => true, 'fingerprint' => $this->fp('order.everyone')]]);
        self::assertSame(0, $this->publish());

        self::assertArrayNotHasKey('order.everyone', $this->toolsBySlug());
        self::assertSame('not read_ok', $this->skipped()['order.everyone']);
    }

    public function test_force_without_an_app_key_is_refused(): void
    {
        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        config()->set('app.key', '');

        self::assertSame(0, $this->publish());

        self::assertArrayNotHasKey('order.everyone', $this->toolsBySlug());
        self::assertStringContainsString('not signed', $this->skipped()['order.everyone']);
        self::assertSame('force_refused', $this->findingsNow()['order.everyone']['status']);
    }

    public function test_force_with_allow_forced_reads_off_is_refused_at_publish_time(): void
    {
        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        config()->set('ai-assistant.tools.allow_forced_reads', false);

        self::assertSame(0, $this->publish());

        self::assertArrayNotHasKey('order.everyone', $this->toolsBySlug());
        self::assertStringContainsString('allow_forced_reads', $this->skipped()['order.everyone']);
    }

    public function test_a_fresh_force_publishes_the_read_with_a_signed_forced_block_even_when_auto_enable_is_off(): void
    {
        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        config()->set('ai-assistant.tools.auto_enable_reads', false);

        self::assertSame(0, $this->publish());

        $tool = $this->toolsBySlug()['order.everyone'];
        self::assertTrue($tool['review']['forced']);
        self::assertSame('developer_modified', $tool['review']['source']);
        self::assertSame(['force_enable'], $tool['review']['fields']);
        self::assertStringContainsString('tenant-scoped', $tool['review']['force_reason']);
        self::assertSame($this->digest('order.everyone'), $tool['review']['evidence_digest']);
        self::assertTrue(ToolManifest::load($this->manifestPath(), ToolManifest::configuredKey())->tool($tool['name'])->isForced());
    }

    public function test_tools_exclude_beats_enabled_true_and_force_enable_at_publish_time(): void
    {
        $this->writeOverrides([
            'order.everyone' => $this->forceOverride(),
            'order.get' => ['enabled' => true, 'fingerprint' => $this->fp('order.get')],
        ]);
        config()->set('ai-assistant.tools.exclude', ['order.everyone', 'order.get']);

        self::assertSame(0, $this->publish());

        self::assertSame('excluded by tools.exclude', $this->skipped()['order.everyone']);
        self::assertSame('excluded by tools.exclude', $this->skipped()['order.get']);
    }

    public function test_a_redundant_force_on_a_read_ok_op_is_ignored(): void
    {
        $this->writeOverrides(['order.get' => [
            'force_enable' => ['reason' => 'Already fine, forced for no reason.', 'evidence_digest' => $this->digest('order.get')],
            'fingerprint' => $this->fp('order.get'),
        ]]);

        self::assertSame(0, $this->publish());

        $tool = $this->toolsBySlug()['order.get'];
        self::assertArrayNotHasKey('review', $tool);
        self::assertSame('redundant_force', $this->findingsNow()['order.get']['status']);
    }

    // ------------------------------------------------- fail closed on a bad file

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedFiles(): array
    {
        $fp = [
            'method' => 'GET', 'uri' => 'orders', 'route_name' => 'orders.index', 'action' => 'A@b', 'auth_guards' => [],
            'path_params' => [], 'query_params' => [['name' => 'status', 'type' => 'string', 'required' => false]],
        ];
        $wrap = static fn (array $overrides): string => (string) json_encode(['schema_version' => 1, 'overrides' => $overrides]);

        return [
            'not json' => ['{nope'],
            'a list' => ['[]'],
            'unknown top-level key' => ['{"schema_version":1,"overrides":{},"extra":1}'],
            'wrong schema version' => ['{"schema_version":2,"overrides":{}}'],
            'unknown override key' => [$wrap(['order.get' => ['enabld' => false]])],
            'wrong type' => [$wrap(['order.get' => ['enabled' => 'yes']])],
            'null value' => [$wrap(['order.get' => ['enabled' => null]])],
            'bad name' => [$wrap(['order.get' => ['name' => 'bad name!', 'fingerprint' => $fp]])],
            'name too long' => [$wrap(['order.get' => ['name' => str_repeat('a', 65), 'fingerprint' => $fp]])],
            'long description' => [$wrap(['order.get' => ['description' => str_repeat('d', 1025), 'fingerprint' => $fp]])],
            'control characters' => [$wrap(['order.get' => ['description' => "bad\x07bell", 'fingerprint' => $fp]])],
            'short force reason' => [$wrap(['order.everyone' => ['force_enable' => ['reason' => 'too short', 'evidence_digest' => 'sha256:'.str_repeat('a', 64)], 'fingerprint' => $fp]])],
            'force with disable' => [$wrap(['order.everyone' => ['enabled' => false, 'force_enable' => ['reason' => str_repeat('r', 25), 'evidence_digest' => 'sha256:'.str_repeat('a', 64)], 'fingerprint' => $fp]])],
            'force without fingerprint' => [$wrap(['order.everyone' => ['force_enable' => ['reason' => str_repeat('r', 25), 'evidence_digest' => 'sha256:'.str_repeat('a', 64)]]])],
            'parameter missing from the fingerprint' => [$wrap(['order.list' => ['parameters' => ['nope' => ['description' => 'x']], 'fingerprint' => $fp]])],
            'parameter without a fingerprint' => [$wrap(['order.list' => ['parameters' => ['status' => ['description' => 'x']]]])],
            'wildcard slug' => [$wrap(['order.*' => ['enabled' => false]])],
            'malformed fingerprint' => [$wrap(['order.get' => ['name' => 'ok_name', 'fingerprint' => ['uri' => 'x']]])],
        ];
    }

    /** @dataProvider malformedFiles */
    #[DataProvider('malformedFiles')]
    public function test_a_malformed_overrides_file_aborts_the_publish_and_leaves_the_manifest_untouched(string $content): void
    {
        $before = (string) file_get_contents($this->manifestPath());
        $files = $this->historyFiles();
        file_put_contents($this->overridesPath(), $content);

        // Even a change that would otherwise be published (a new exclude) must not go out.
        config()->set('ai-assistant.tools.exclude', ['order.get']);

        self::assertSame(1, $this->publish());
        self::assertSame($before, (string) file_get_contents($this->manifestPath()));
        self::assertSame($files, $this->historyFiles());
        self::assertSame(1, $this->publish(['--dry-run' => true]));
        self::assertSame(1, $this->publish(['--check' => true]));
    }

    // --------------------------------------------------------------- tampering

    public function test_removing_the_forced_flag_or_editing_the_reason_in_the_manifest_is_refused(): void
    {
        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        self::assertSame(0, $this->publish());
        $data = $this->manifestArray();
        $index = array_search('order.everyone', array_column($data['tools'], 'slug'), true);

        $stripped = $data;
        unset($stripped['tools'][$index]['review']);
        try {
            ToolManifest::fromJson((string) json_encode($stripped), ToolManifest::configuredKey());
            self::fail('Expected ManifestInvalid');
        } catch (ManifestInvalid) {
            $this->addToAssertionCount(1);
        }

        $unforced = $data;
        $unforced['tools'][$index]['review']['forced'] = false;
        $edited = $data;
        $edited['tools'][$index]['review']['force_reason'] = 'Totally verified, trust me.';

        foreach ([$unforced, $edited] as $tampered) {
            try {
                ToolManifest::fromJson((string) json_encode($tampered), ToolManifest::configuredKey());
                self::fail('Expected ManifestInvalid');
            } catch (ManifestInvalid) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------- merge and naming

    public function test_a_fresh_override_applies_name_description_and_parameter_descriptions(): void
    {
        $this->writeOverrides(['order.list' => [
            'name' => 'list_my_orders',
            'description' => "List my orders.\nNewest first.",
            'parameters' => ['status' => ['description' => 'open or closed']],
            'fingerprint' => $this->fp('order.list'),
            'reviewed_by' => 'jane',
        ]]);

        self::assertSame(0, $this->publish());

        $tool = $this->toolsBySlug()['order.list'];
        self::assertSame('list_my_orders', $tool['name']);
        self::assertSame("List my orders.\nNewest first.", $tool['description']);
        self::assertSame('open or closed', $tool['input_schema']['properties']['status']['description']);
        self::assertSame(['source' => 'developer_modified', 'fields' => ['name', 'description', 'parameters'], 'forced' => false], $tool['review']);
        self::assertSame(['path', 'sha256'], array_keys($this->manifestArray()['overrides']));
        self::assertSame(hash_file('sha256', $this->overridesPath()), $this->manifestArray()['overrides']['sha256']);
        self::assertArrayNotHasKey('review_findings', $this->manifestArray());
    }

    public function test_the_overrides_file_wins_over_tools_descriptions_and_the_shadowing_is_reported(): void
    {
        config()->set('ai-assistant.tools.descriptions', ['order.list' => 'From config.', 'order.get' => 'Config only.']);
        $this->writeOverrides(['order.list' => ['description' => 'From the file.', 'fingerprint' => $this->fp('order.list')]]);

        self::assertSame(0, $this->publish());

        self::assertSame('From the file.', $this->toolsBySlug()['order.list']['description']);
        self::assertSame('Config only.', $this->toolsBySlug()['order.get']['description']);
        self::assertSame('config_description_shadowed', $this->findingsNow()['order.list']['status']);
    }

    public function test_a_developer_name_keeps_its_name_and_the_colliding_auto_name_gets_a_suffix(): void
    {
        // order.get is published first? No: give it the auto name of order.list.
        $this->writeOverrides(['order.get' => ['name' => 'order_list', 'fingerprint' => $this->fp('order.get')]]);

        self::assertSame(0, $this->publish());

        $tools = $this->toolsBySlug();
        self::assertSame('order_list', $tools['order.get']['name']);
        self::assertSame('order_list_2', $tools['order.list']['name']);
    }

    public function test_enabled_true_publishes_under_auto_enable_off_and_enabled_false_removes(): void
    {
        config()->set('ai-assistant.tools.auto_enable_reads', false);
        $this->writeOverrides([
            'order.get' => ['enabled' => true, 'fingerprint' => $this->fp('order.get')],
            'order.list' => ['enabled' => false],
        ]);

        self::assertSame(0, $this->publish());

        self::assertSame(['order.get'], array_keys($this->toolsBySlug()));
        self::assertSame('disabled by review override', $this->skipped()['order.list']);
    }

    // --------------------------------------------------------------- stale

    /**
     * @return array<string, array{0: callable, 1: string}> change applied to the PINNED fingerprint of order.get, expected diff
     */
    public static function pinnedChanges(): array
    {
        return [
            'uri' => [static fn (array $f): array => ['uri' => 'orders/old/{order}'] + $f, 'uri changed: orders/old/{order} → orders/{order}'],
            'method' => [static fn (array $f): array => ['method' => 'HEAD'] + $f, 'method changed: HEAD → GET'],
            'action' => [static fn (array $f): array => ['action' => 'App\\OldController@show'] + $f, 'action changed: App\\OldController@show → Fixtures\\GatewayShop\\Http\\Controllers\\OrderController@show'],
            'route name' => [static fn (array $f): array => ['route_name' => 'orders.old'] + $f, 'route_name changed: orders.old → orders.show'],
            'where constraint' => [static function (array $f): array {
                $f['path_params'][0]['pattern'] = '^(?:\\d+)$';

                return $f;
            }, 'path param order changed: pattern ^(?:\\d+)$ → ^(?:[0-9]+)$'],
            'auth guard' => [static fn (array $f): array => ['auth_guards' => ['admin']] + $f, 'auth_guards changed: [admin] → []'],
            'path param renamed' => [static function (array $f): array {
                $f['path_params'][0]['name'] = 'id';

                return $f;
            }, 'path param removed: id; added: order'],
            'query param removed in code' => [static function (array $f): array {
                $f['query_params'][] = ['name' => 'gone', 'required' => false, 'type' => 'string'];

                return $f;
            }, 'query param removed: gone'],
        ];
    }

    /** @dataProvider pinnedChanges */
    #[DataProvider('pinnedChanges')]
    public function test_any_fingerprint_change_makes_the_override_stale_with_the_exact_diff_and_applies_nothing_but_the_baseline(callable $change, string $expected): void
    {
        $pinned = $this->fp('order.get');
        $pinned = $change($pinned);
        $this->writeOverrides(['order.get' => [
            'name' => 'get_my_order',
            'description' => 'Custom description.',
            'fingerprint' => $pinned,
        ]]);

        self::assertSame(0, $this->publish());

        $finding = $this->findingsNow()['order.get'];
        self::assertSame('stale', $finding['status']);
        self::assertStringContainsString($expected, $finding['detail']);

        // The baseline is published: neither the name nor the description is applied.
        $tool = $this->toolsBySlug()['order.get'];
        self::assertSame('order_get', $tool['name']);
        self::assertStringNotContainsString('Custom description', $tool['description']);
        self::assertArrayNotHasKey('review', $tool);

        self::assertSame(1, $this->publish(['--strict' => true]));
    }

    public function test_a_query_param_added_in_code_is_stale_with_the_exact_diff(): void
    {
        $pinned = $this->fp('order.list');
        $pinned['query_params'] = array_slice($pinned['query_params'], 0, 1);
        $this->writeOverrides(['order.list' => ['description' => 'Custom.', 'fingerprint' => $pinned]]);

        self::assertSame(0, $this->publish());

        self::assertStringContainsString('query param added:', $this->findingsNow()['order.list']['detail']);
        self::assertStringNotContainsString('Custom.', $this->toolsBySlug()['order.list']['description']);
    }

    public function test_a_query_param_type_change_is_stale_with_the_exact_diff(): void
    {
        $pinned = $this->fp('order.list');
        foreach ($pinned['query_params'] as &$param) {
            if ($param['name'] === 'status') {
                $param['type'] = 'integer';
            }
        }
        unset($param);
        $this->writeOverrides(['order.list' => ['description' => 'Custom.', 'fingerprint' => $pinned]]);

        self::assertSame(0, $this->publish());

        self::assertSame('query param status changed: type integer → string', $this->findingsNow()['order.list']['detail']);
    }

    public function test_a_stale_enable_only_or_forced_tool_is_not_published_but_a_stale_disable_still_applies(): void
    {
        config()->set('ai-assistant.tools.auto_enable_reads', false);
        $stale = static function (array $fp): array {
            $fp['uri'] = 'old/uri';

            return $fp;
        };
        $this->writeOverrides([
            'order.get' => ['enabled' => true, 'fingerprint' => $stale($this->fp('order.get'))],
            'order.everyone' => ['force_enable' => $this->forceOverride()['force_enable'], 'fingerprint' => $stale($this->fp('order.everyone'))],
            'order.list' => ['enabled' => false, 'name' => 'x_list', 'fingerprint' => $stale($this->fp('order.list'))],
        ]);

        self::assertSame(0, $this->publish());

        self::assertSame([], array_keys($this->toolsBySlug()));
        self::assertStringStartsWith('not in tools.include', $this->skipped()['order.get']);
        self::assertStringStartsWith('override needs review', $this->skipped()['order.everyone']);
        self::assertSame('disabled by review override', $this->skipped()['order.list']);
        self::assertSame(1, $this->publish(['--strict' => true]));
    }

    public function test_an_unpinned_override_is_treated_as_stale(): void
    {
        $this->writeOverrides(['order.get' => ['description' => 'Hand written, never reviewed.']]);

        self::assertSame(0, $this->publish());

        self::assertSame('unpinned', $this->findingsNow()['order.get']['status']);
        self::assertStringNotContainsString('Hand written', $this->toolsBySlug()['order.get']['description']);
        self::assertSame(1, $this->publish(['--strict' => true]));
    }

    public function test_an_evidence_digest_change_makes_a_forced_read_stale_but_not_a_description_on_a_read_ok_op(): void
    {
        $force = $this->forceOverride();
        $force['force_enable']['evidence_digest'] = 'sha256:'.str_repeat('0', 64);
        $this->writeOverrides([
            'order.everyone' => $force,
            'order.get' => ['description' => 'Still fresh.', 'fingerprint' => $this->fp('order.get')],
        ]);

        self::assertSame(0, $this->publish());

        self::assertSame('evidence digest changed', $this->findingsNow()['order.everyone']['detail']);
        self::assertArrayNotHasKey('order.everyone', $this->toolsBySlug());
        self::assertSame('Still fresh.', $this->toolsBySlug()['order.get']['description']);
        self::assertArrayNotHasKey('order.get', $this->findingsNow());
    }

    public function test_citations_do_not_change_the_evidence_digest_but_a_statement_does(): void
    {
        $before = $this->digest('order.get');

        $this->editOp('order.get', function (array $op): array {
            foreach ($op['evidence'] as &$e) {
                foreach ($e['citations'] ?? [] as &$c) {
                    $c['line'] = ($c['line'] ?? 1) + 100;
                }
            }

            return $op;
        });
        self::assertSame($before, $this->digest('order.get'));

        $this->editOp('order.get', function (array $op): array {
            $op['evidence'][] = ['category' => 'ownership', 'strength' => 'weak_inference', 'statement' => 'A new statement.', 'citations' => []];

            return $op;
        });
        self::assertNotSame($before, $this->digest('order.get'));
    }

    public function test_a_removed_route_gives_a_baseline_skip_and_a_stale_finding(): void
    {
        $this->editOp('order.get', function (array $op): array {
            $op['entry_points'][0]['name'] = 'orders.gone';
            $op['entry_points'][0]['uri'] = 'orders/gone/{order}';

            return $op;
        });
        $this->writeOverrides(['order.get' => ['description' => 'x', 'fingerprint' => $this->fp('order.list')]]);

        self::assertSame(0, $this->publish());

        self::assertStringContainsString('route not found', $this->skipped()['order.get']);
        self::assertStringStartsWith('route not bindable', $this->findingsNow()['order.get']['detail']);
    }

    public function test_an_override_for_a_slug_that_left_the_report_is_orphaned_with_a_move_suggestion(): void
    {
        $this->writeOverrides([
            'order.old' => ['description' => 'Old slug.', 'fingerprint' => $this->fp('order.get')],
            'nothing.like.it' => ['enabled' => false],
        ]);

        self::assertSame(0, $this->publish());

        $findings = $this->findingsNow();
        self::assertSame('orphaned', $findings['order.old']['status']);
        self::assertStringContainsString('ai:review move order.old --to=order.get', $findings['order.old']['detail']);
        self::assertSame('orphaned', $findings['nothing.like.it']['status']);
        self::assertStringNotContainsString('move', $findings['nothing.like.it']['detail']);
        self::assertArrayNotHasKey('order.old', $this->toolsBySlug());
        self::assertSame(1, $this->publish(['--strict' => true]));
    }

    public function test_an_override_on_an_op_that_became_a_write_is_ineffective(): void
    {
        $this->editOp('order.get', function (array $op): array {
            $op['kind'] = 'write';

            return $op;
        });
        $this->writeOverrides(['order.get' => ['enabled' => true, 'fingerprint' => $this->fp('order.list')]]);

        self::assertSame(0, $this->publish());

        self::assertSame('kind=write', $this->skipped()['order.get']);
        self::assertSame('ineffective_kind', $this->findingsNow()['order.get']['status']);
        self::assertSame(1, $this->publish(['--strict' => true]));
    }

    public function test_publishing_and_rediscovery_never_modify_the_overrides_file(): void
    {
        $this->writeOverrides([
            'order.old' => ['description' => 'Orphan.', 'fingerprint' => $this->fp('order.get')],
            'order.get' => ['description' => 'Stale.', 'fingerprint' => ['uri' => 'x'] + $this->fp('order.get')],
        ]);
        $bytes = (string) file_get_contents($this->overridesPath());

        self::assertSame(0, $this->publish());
        $this->publishRealTools();
        self::assertSame(0, $this->publish(['--dry-run' => true]));

        self::assertSame($bytes, (string) file_get_contents($this->overridesPath()));
    }
}
