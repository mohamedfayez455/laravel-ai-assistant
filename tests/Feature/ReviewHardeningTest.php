<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Fixtures\GatewayShop\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Review\FileVersionRepository;
use MohamedFayez\AiAssistant\Tests\ReviewTestCase;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Security-review follow-ups: rollback honours current overrides and policy,
 * full binding/schema comparison, journal compensation, --output identity,
 * fingerprint coverage and atomic writes.
 */
final class ReviewHardeningTest extends ReviewTestCase
{
    private function dropReasons(callable $rollback): string
    {
        try {
            $rollback();
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused $e) {
            return $e->getMessage();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function journal(): array
    {
        return array_map(static fn (string $l): array => json_decode($l, true), file($this->historyDir().'/journal.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    // ------------------------------------------------------------------- W1

    public function test_a_rollback_does_not_restore_a_tool_the_current_overrides_disable(): void
    {
        $this->manager()->disable('order.get', $this->actor());
        self::assertSame(0, $this->publish());

        $message = $this->dropReasons(fn () => $this->manager()->rollback(1, $this->actor()));
        self::assertStringContainsString('order.get: disabled by review override', $message);

        $result = $this->manager()->rollback(1, $this->actor(), true);
        self::assertSame(['order.get'], array_column($result->dropped, 'slug'));
        self::assertArrayNotHasKey('order.get', $this->toolsBySlug());
        self::assertArrayHasKey('order.list', $this->toolsBySlug());
    }

    public function test_a_rollback_does_not_restore_a_forced_tool_whose_force_was_revoked_or_deleted(): void
    {
        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        self::assertSame(0, $this->publish());
        $forced = $this->manifestArray()['version'];

        foreach (['revoked' => fn () => $this->manager()->revokeForce('order.everyone', $this->actor()), 'deleted' => fn () => unlink($this->overridesPath())] as $label => $remove) {
            $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
            self::assertSame(0, $this->publish());
            $remove();
            self::assertSame(0, $this->publish());
            self::assertArrayNotHasKey('order.everyone', $this->toolsBySlug(), $label);

            $message = $this->dropReasons(fn () => $this->manager()->rollback($forced, $this->actor()));
            self::assertStringContainsString('no longer hold a fresh force_enable', $message, $label);

            $this->manager()->rollback($forced, $this->actor(), true);
            self::assertArrayNotHasKey('order.everyone', $this->toolsBySlug(), $label);
        }
    }

    public function test_a_rollback_does_not_restore_a_forced_tool_whose_override_went_stale(): void
    {
        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        self::assertSame(0, $this->publish());
        $forced = $this->manifestArray()['version'];
        $stale = $this->forceOverride();
        $stale['fingerprint']['uri'] = 'old/uri';
        $this->writeOverrides(['order.everyone' => $stale]);

        self::assertStringContainsString('fresh force_enable', $this->dropReasons(fn () => $this->manager()->rollback($forced, $this->actor())));
    }

    public function test_a_rollback_honours_exclude_and_the_include_policy(): void
    {
        config()->set('ai-assistant.tools.exclude', ['order.list']);
        $message = $this->dropReasons(fn () => $this->manager()->rollback(1, $this->actor()));
        self::assertStringContainsString('order.list: excluded by tools.exclude', $message);

        config()->set('ai-assistant.tools.exclude', []);
        config()->set('ai-assistant.tools.auto_enable_reads', false);
        config()->set('ai-assistant.tools.include', ['order.get']);

        self::assertStringContainsString('not in tools.include', $this->dropReasons(fn () => $this->manager()->rollback(1, $this->actor())));

        $this->manager()->rollback(1, $this->actor(), true);
        self::assertSame(['order.get'], array_keys($this->toolsBySlug()));

        // A fresh enabled:true override re-admits a tool under auto_enable_reads = false.
        $this->manager()->enable('order.list', $this->actor());
        $this->manager()->rollback(1, $this->actor(), true);
        self::assertSame(['order.get', 'order.list'], array_keys($this->toolsBySlug()));
    }

    // ------------------------------------------------------------------- W2

    public function test_a_rollback_drops_a_tool_when_a_query_param_was_added_or_renamed(): void
    {
        config()->set('ai-assistant.tools.exclude', ['order.list']);
        self::assertSame(0, $this->publish());
        config()->set('ai-assistant.tools.exclude', []);

        $this->editOp('order.list', function (array $op): array {
            foreach ($op['parameters'] as &$p) {
                if ($p['name'] === 'status') {
                    $p['name'] = 'state';
                }
            }

            return $op;
        });

        $message = $this->dropReasons(fn () => $this->manager()->rollback(1, $this->actor()));
        self::assertStringContainsString('order.list: the live route changed: query param removed: status; added: state', $message);
    }

    public function test_a_rollback_drops_a_tool_whose_input_schema_changed(): void
    {
        $this->editOp('order.list', function (array $op): array {
            foreach ($op['parameters'] as &$p) {
                if ($p['name'] === 'status') {
                    $p['type'] = 'integer';
                }
            }

            return $op;
        });
        config()->set('ai-assistant.tools.exclude', ['order.get']);
        self::assertSame(0, $this->publish());
        config()->set('ai-assistant.tools.exclude', []);

        self::assertStringContainsString('input schema changed', $this->dropReasons(fn () => $this->manager()->rollback(1, $this->actor())));
    }

    public function test_a_rollback_drops_a_tool_whose_auth_guard_or_route_name_changed(): void
    {
        config()->set('ai-assistant.tools.exclude', ['order.get']);
        self::assertSame(0, $this->publish());
        config()->set('ai-assistant.tools.exclude', []);
        $route = $this->app['router']->getRoutes()->getByName('admin.orders.index');
        $route->middleware('auth:token');
        $route->computedMiddleware = null;

        self::assertStringContainsString('admin_order.list: the live route changed: auth_guards changed', $this->dropReasons(fn () => $this->manager()->rollback(1, $this->actor())));
    }

    // ------------------------------------------------------------------- W3

    public function test_a_failed_manifest_write_deletes_the_history_file_and_journals_the_failure(): void
    {
        unlink($this->manifestPath());
        mkdir($this->manifestPath());
        $files = $this->historyFiles();

        try {
            $this->manager()->publish($this->actor());
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused) {
            $this->addToAssertionCount(1);
        }

        self::assertSame($files, $this->historyFiles());
        $types = array_column($this->journal(), 'type');
        self::assertSame(['tools_published', 'tools_publish_failed'], array_slice($types, -2));
        self::assertSame('publish', $this->journal()[count($this->journal()) - 1]['action']);
        rmdir($this->manifestPath());
    }

    // ------------------------------------------------------------------- W4

    /**
     * @return array<string, array{0: string}>
     */
    public static function liveSpellings(): array
    {
        return [
            'dot segment' => ['/tools/./manifest.json'],
            'parent segment' => ['/tools/../tools/manifest.json'],
            'symlinked directory' => ['/lnk/manifest.json'],
        ];
    }

    /** @dataProvider liveSpellings */
    #[DataProvider('liveSpellings')]
    public function test_any_spelling_of_the_live_manifest_takes_the_versioned_path(string $suffix): void
    {
        symlink($this->dir.'/tools', $this->dir.'/lnk');
        config()->set('ai-assistant.tools.exclude', ['order.get']);

        self::assertSame(0, $this->publish(['--output' => $this->dir.$suffix]));

        self::assertSame(2, $this->manifestArray()['version']);
        self::assertCount(2, $this->historyFiles());
        self::assertNotContains('export', array_column($this->journal(), 'type'));
        unlink($this->dir.'/lnk');
    }

    public function test_a_relative_spelling_of_the_live_manifest_is_the_live_manifest(): void
    {
        $cwd = getcwd();
        chdir($this->dir);
        try {
            config()->set('ai-assistant.tools.exclude', ['order.get']);
            self::assertSame(0, $this->publish(['--output' => 'tools/manifest.json']));
        } finally {
            chdir($cwd);
        }

        self::assertSame(2, $this->manifestArray()['version']);
    }

    public function test_a_genuine_export_is_unversioned_and_journalled_as_an_export(): void
    {
        config()->set('ai-assistant.tools.exclude', ['order.get']);
        $live = (string) file_get_contents($this->manifestPath());

        self::assertSame(0, $this->publish(['--output' => $this->dir.'/elsewhere.json']));

        self::assertFileExists($this->dir.'/elsewhere.json');
        self::assertSame($live, (string) file_get_contents($this->manifestPath()));
        self::assertCount(1, $this->historyFiles());
        $last = $this->journal()[count($this->journal()) - 1];
        self::assertSame(['export', $this->dir.'/elsewhere.json', $last['actor'] === 'tester' ? 'tester' : $last['actor']], [$last['type'], $last['path'], $last['actor']]);
    }

    // ------------------------------------------------------------------- W5

    public function test_the_fingerprint_covers_the_input_schema_but_not_its_descriptions(): void
    {
        $fp = $this->fp('order.list');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fp['schema_hash']);

        $stale = $fp;
        $stale['schema_hash'] = str_repeat('0', 64);
        $this->writeOverrides(['order.list' => ['description' => 'x', 'fingerprint' => $stale]]);
        self::assertSame('input schema changed', $this->findingsNow()['order.list']['detail']);

        // Wording is not a change: a parameter description override keeps it fresh.
        $this->writeOverrides(['order.list' => ['parameters' => ['status' => ['description' => 'Pick one.']], 'fingerprint' => $fp]]);
        self::assertArrayNotHasKey('order.list', $this->findingsNow());
        self::assertSame(0, $this->publish());
        self::assertSame($fp['schema_hash'], $this->fp('order.list')['schema_hash']);
    }

    public function test_the_fingerprint_covers_authorization_middleware(): void
    {
        Route::middleware(['web', 'auth', 'can:viewAny,Fixtures\\GatewayShop\\Models\\Order', 'throttle:5,1'])->get('orders-can', [OrderController::class, 'index'])->name('orders.can');
        $this->app['router']->getRoutes()->refreshNameLookups();
        $report = $this->report();
        $op = $this->op('order.list');
        $op['slug'] = 'order.listcan';
        $op['entry_points'][0]['uri'] = 'orders-can';
        $op['entry_points'][0]['name'] = 'orders.can';
        $report['operations'][] = $op;
        file_put_contents($this->reportPath(), json_encode($report));

        $fp = $this->fp('order.listcan');
        self::assertSame(['can:viewAny,Fixtures\\GatewayShop\\Models\\Order'], $fp['middleware']);

        $pinned = $fp;
        $pinned['middleware'] = [];
        $this->writeOverrides(['order.listcan' => ['description' => 'x', 'fingerprint' => $pinned]]);

        self::assertStringContainsString('authorization middleware changed: [] → [can:viewAny', $this->findingsNow()['order.listcan']['detail']);
    }

    public function test_an_old_fingerprint_without_the_new_keys_still_parses_but_is_stale(): void
    {
        $old = $this->fp('order.get');
        unset($old['middleware'], $old['schema_hash']);
        $this->writeOverrides(['order.get' => ['description' => 'x', 'fingerprint' => $old]]);

        self::assertSame('stale', $this->findingsNow()['order.get']['status']);
    }

    // ------------------------------------------------------- cheap hardenings

    public function test_forced_tools_are_hidden_and_refused_when_the_manifest_is_unkeyed(): void
    {
        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        self::assertSame(0, $this->publish());
        $forced = ToolManifest::load($this->manifestPath(), ToolManifest::configuredKey());

        // A forged plain-sha256 manifest that contains a forced tool.
        $plain = ToolManifest::create('t', 'v', [], $forced->tools, [], null);
        file_put_contents($this->manifestPath(), $plain->toJson());
        config()->set('app.key', '');
        clearstatcache();

        self::assertNull($this->app->make(ToolRegistry::class)->find('order_everyone'));
        self::assertNotNull($this->app->make(ToolRegistry::class)->find('order_get'));
        self::assertSame('unknown_tool', $this->execute('order_everyone', [], GuardAuthContext::for($this->alice))->status);
    }

    public function test_a_forged_history_file_is_not_trusted_as_the_parent(): void
    {
        $dir = $this->historyDir();
        $v1 = $dir.'/'.$this->historyFiles()[0];
        $forged = json_decode((string) file_get_contents($v1), true);
        $forged['tools'][0]['binding']['uri'] = 'admin/users';
        // Same (unsigned) manifest_hash field, newer number, tampered tools.
        file_put_contents($dir.'/v000009-'.substr($forged['manifest_hash'], 0, 12).'.json', json_encode($forged));

        $repo = new FileVersionRepository($dir, ToolManifest::configuredKey());
        self::assertSame(1, $repo->findByHash($forged['manifest_hash'])->number);

        unlink($v1);
        self::assertNull($repo->findByHash($forged['manifest_hash']));
    }

    public function test_the_parent_version_ignores_the_unsigned_version_key_of_the_manifest(): void
    {
        $data = $this->manifestArray();
        $data['version'] = 77;
        file_put_contents($this->manifestPath(), json_encode($data));
        foreach ($this->historyFiles() as $f) {
            unlink($this->historyDir().'/'.$f);
        }

        config()->set('ai-assistant.tools.exclude', ['order.get']);
        $result = $this->manager()->publish($this->actor());

        self::assertNull($this->manifestArray()['parent_version']);
        self::assertSame(1, $result->version);
    }

    public function test_writes_are_atomic_and_keep_the_file_mode(): void
    {
        chmod($this->manifestPath(), 0640);
        config()->set('ai-assistant.tools.exclude', ['order.get']);
        self::assertSame(0, $this->publish());
        clearstatcache();
        self::assertSame(0640, fileperms($this->manifestPath()) & 0777);

        file_put_contents($this->overridesPath(), json_encode(['schema_version' => 1, 'overrides' => []]));
        chmod($this->overridesPath(), 0664);
        $this->manager()->disable('order.list', $this->actor());
        clearstatcache();
        self::assertSame(0664, fileperms($this->overridesPath()) & 0777);

        // No temp files are left behind.
        self::assertSame([], glob($this->dir.'/.tmp*') ?: []);
        self::assertSame([], glob($this->dir.'/tools/.tmp*') ?: []);
    }

    public function test_the_overrides_provenance_is_never_an_absolute_path(): void
    {
        $this->writeOverrides(['order.list' => ['enabled' => false]]);
        self::assertSame(0, $this->publish());

        // The temp dir is outside base_path(): only the file name is stored.
        self::assertSame('overrides.json', $this->manifestArray()['overrides']['path']);

        config()->set('ai-assistant.review.overrides_path', base_path('ai-assistant/overrides.json'));
        @mkdir(base_path('ai-assistant'), 0755, true);
        copy($this->overridesPath(), base_path('ai-assistant/overrides.json'));
        try {
            self::assertSame(0, $this->publish(['--dry-run' => true]));
            self::assertSame('ai-assistant/overrides.json', $this->manager()->publish($this->actor(), true)->manifest->overrides['path']);
        } finally {
            @unlink(base_path('ai-assistant/overrides.json'));
            @rmdir(base_path('ai-assistant'));
        }
    }

    public function test_name_uniqueness_aborts_only_among_applied_overrides(): void
    {
        $fresh = fn (string $slug, string $name): array => ['name' => $name, 'fingerprint' => $this->fp($slug)];
        $stale = fn (string $slug, string $name): array => ['name' => $name, 'fingerprint' => ['uri' => 'old'] + $this->fp($slug)];

        // Two fresh equal names: fatal, the manifest stays.
        $bytes = (string) file_get_contents($this->manifestPath());
        $this->writeOverrides(['order.get' => $fresh('order.get', 'Same'), 'order.list' => $fresh('order.list', 'same')]);
        self::assertSame(1, $this->publish());
        self::assertSame($bytes, (string) file_get_contents($this->manifestPath()));

        // A stale or orphaned override sharing a name is only a finding.
        $this->writeOverrides([
            'order.get' => $fresh('order.get', 'Same'),
            'order.list' => $stale('order.list', 'same'),
            'order.old' => ['name' => 'SAME', 'fingerprint' => $this->fp('order.invoice')],
        ]);
        self::assertSame(0, $this->publish());
        self::assertSame('Same', $this->toolsBySlug()['order.get']['name']);
        $collisions = array_filter($this->manager()->publish($this->actor(), true)->findings, static fn ($f): bool => $f->status === 'name_collision');
        self::assertSame(['order.list', 'order.old'], array_values(array_map(static fn ($f): string => $f->slug, $collisions)));
    }

    public function test_editing_a_name_already_used_by_another_override_is_refused(): void
    {
        $this->manager()->edit('order.list', ['name' => 'same'], $this->actor());

        $this->expectException(InvalidOverrides::class);
        $this->manager()->edit('order.get', ['name' => 'SAME'], $this->actor());
    }
}
