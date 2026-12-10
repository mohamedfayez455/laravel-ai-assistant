<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Review\FileVersionRepository;
use MohamedFayez\AiAssistant\Support\FileLock;
use MohamedFayez\AiAssistant\Tests\ReviewTestCase;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

final class ReviewVersioningTest extends ReviewTestCase
{
    /**
     * Publish a different tool set each time (exclude one more op).
     *
     * @param  list<string>  $exclude
     */
    private function publishExcluding(array $exclude): void
    {
        config()->set('ai-assistant.tools.exclude', $exclude);
        self::assertSame(0, $this->publish());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function journal(): array
    {
        return array_map(static fn (string $l): array => json_decode($l, true), file($this->historyDir().'/journal.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    public function test_the_first_publish_is_v1_and_each_changed_publish_adds_a_version_and_a_history_file(): void
    {
        self::assertCount(1, $this->historyFiles());
        self::assertSame(1, $this->manifestArray()['version']);
        self::assertNull($this->manifestArray()['parent_version']);

        $this->publishExcluding(['order.get']);

        self::assertCount(2, $this->historyFiles());
        $manifest = $this->manifestArray();
        self::assertSame([2, 1, null], [$manifest['version'], $manifest['parent_version'], $manifest['rolled_back_from']]);
        self::assertMatchesRegularExpression('/^v000002-[0-9a-f]{12}\.json$/', $this->historyFiles()[1]);
        self::assertSame($manifest['manifest_hash'], json_decode((string) file_get_contents($this->historyDir().'/'.$this->historyFiles()[1]), true)['manifest_hash']);
    }

    public function test_an_identical_publish_creates_no_version_and_only_a_journal_line(): void
    {
        $bytes = (string) file_get_contents($this->manifestPath());
        $lines = count($this->journal());

        self::assertSame(0, $this->publish());

        self::assertCount(1, $this->historyFiles());
        self::assertSame($bytes, (string) file_get_contents($this->manifestPath()));
        self::assertStringContainsString('unchanged (v1)', Artisan::output());
        self::assertCount($lines + 1, $this->journal());
        $journal = $this->journal();
        self::assertTrue($journal[count($journal) - 1]['unchanged']);
    }

    public function test_retention_prunes_the_oldest_and_never_the_current_version(): void
    {
        config()->set('ai-assistant.review.history_keep', 2);
        $this->publishExcluding(['order.get']);
        $this->publishExcluding(['order.get', 'order.list']);
        $this->publishExcluding(['order.get', 'order.list', 'whoami']);

        $files = $this->historyFiles();
        self::assertCount(2, $files);
        self::assertStringStartsWith('v000003', $files[0]);
        self::assertStringStartsWith('v000004', $files[1]);

        // The repository keeps the current version even when it is the oldest.
        $repo = new FileVersionRepository($this->historyDir(), ToolManifest::configuredKey(), 1);
        self::assertSame([4], $repo->prune(3));
        self::assertSame([3], array_map(static fn ($v): int => $v->number, $repo->all()));
    }

    public function test_two_managers_publishing_get_distinct_numbers_and_no_write_is_lost(): void
    {
        config()->set('ai-assistant.tools.exclude', ['order.get']);
        $a = $this->manager();
        config()->set('ai-assistant.tools.exclude', ['order.list']);
        $b = $this->manager();

        $first = $a->publish($this->actor());
        $second = $b->publish($this->actor());

        self::assertSame([2, 3], [$first->version, $second->version]);
        self::assertCount(3, $this->historyFiles());
        // Exclusive create: an existing number is never overwritten.
        $repo = new FileVersionRepository($this->historyDir(), ToolManifest::configuredKey());
        $versions = array_map(static fn ($v): int => $v->number, $repo->all());
        self::assertSame([1, 2, 3], $versions);
    }

    public function test_the_review_lock_serialises_processes(): void
    {
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is unavailable');
        }

        $lockFile = $this->dir.'/held.lock';
        $holder = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "held\n"; usleep(700000);', $lockFile], [1 => ['pipe', 'w']], $pipes);
        self::assertSame("held\n", fgets($pipes[1]));

        $start = microtime(true);
        $ran = (new FileLock($lockFile, 10))->run(static fn (): bool => true);
        $waited = microtime(true) - $start;
        proc_close($holder);

        self::assertTrue($ran);
        self::assertGreaterThan(0.3, $waited, 'the lock must make the second process wait');

        // A holder that never lets go makes the waiter give up instead of hanging.
        $stuck = fopen($lockFile, 'c');
        flock($stuck, LOCK_EX);
        try {
            (new FileLock($lockFile, 0.2))->run(static fn (): bool => true);
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused) {
            $this->addToAssertionCount(1);
        } finally {
            fclose($stuck);
        }
    }

    public function test_the_lock_is_reentrant_within_one_instance(): void
    {
        $lock = new FileLock($this->dir.'/re.lock', 0.2);

        self::assertSame('inner', $lock->run(static fn () => $lock->run(static fn (): string => 'inner')));
    }

    // ---------------------------------------------------------------- rollback

    public function test_a_successful_rollback_creates_a_new_version_with_rolled_back_from(): void
    {
        $v1Tools = array_column($this->manifestArray()['tools'], 'slug');
        $this->publishExcluding(['order.*']);
        self::assertNotSame($v1Tools, array_column($this->manifestArray()['tools'], 'slug'));

        config()->set('ai-assistant.tools.exclude', []);
        $result = $this->manager()->rollback(1, $this->actor());

        self::assertTrue($result->written);
        self::assertSame(3, $result->version);
        $manifest = $this->manifestArray();
        self::assertSame([3, 2, 1], [$manifest['version'], $manifest['parent_version'], $manifest['rolled_back_from']]);
        self::assertSame($v1Tools, array_column($manifest['tools'], 'slug'));
        self::assertNotNull(ToolManifest::fromJson((string) file_get_contents($this->manifestPath()), ToolManifest::configuredKey()));
        self::assertCount(3, $this->historyFiles());
        $journal = $this->journal();
        self::assertSame(['rollback', 1], [$journal[count($journal) - 1]['action'], $journal[count($journal) - 1]['rolled_back_from']]);

        // The next normal publish applies the current config/overrides again (here: the same tools).
        self::assertSame(0, $this->publish());
        self::assertSame(3, $this->manifestArray()['version']);
        config()->set('ai-assistant.tools.exclude', ['order.get']);
        self::assertSame(0, $this->publish());
        self::assertSame(4, $this->manifestArray()['version']);
    }

    public function test_a_rollback_drops_a_tool_whose_route_changed_and_aborts_without_allow_drops(): void
    {
        $this->publishExcluding(['order.*']);
        config()->set('ai-assistant.tools.exclude', []);
        // The live route no longer points where the version bound it.
        $this->app['router']->getRoutes()->getByName('orders.show')->uses('Fixtures\\GatewayShop\\Http\\Controllers\\OrderController@invoice');

        try {
            $this->manager()->rollback(1, $this->actor());
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('order.get', $e->getMessage());
            self::assertStringContainsString('--allow-drops', $e->getMessage());
        }
        self::assertSame(2, $this->manifestArray()['version']);

        $result = $this->manager()->rollback(1, $this->actor(), true);

        self::assertSame('order.get', $result->dropped[0]['slug']);
        self::assertArrayNotHasKey('order.get', $this->toolsBySlug());
        self::assertStringStartsWith('dropped by rollback', $this->skipped()['order.get']);
    }

    public function test_a_rollback_drops_a_tool_whose_operation_is_now_a_write_or_no_longer_read_ok(): void
    {
        $this->publishExcluding(['order.*']);
        config()->set('ai-assistant.tools.exclude', []);
        $this->editOp('order.get', function (array $op): array {
            $op['kind'] = 'write';

            return $op;
        });
        $this->editOp('order.list', function (array $op): array {
            $op['eligibility']['read_ok'] = false;

            return $op;
        });
        $this->editOp('order.export', function (array $op): array {
            $op['has_conflict'] = true;

            return $op;
        });
        $this->editOp('order.invoice', function (array $op): array {
            $op['slug'] = 'order.invoice.renamed';

            return $op;
        });

        $result = $this->manager()->rollback(1, $this->actor(), true);

        $dropped = array_column($result->dropped, 'reason', 'slug');
        self::assertStringContainsString('kind=write', $dropped['order.get']);
        self::assertStringContainsString('no longer read_ok', $dropped['order.list']);
        self::assertStringContainsString('conflict', $dropped['order.export']);
        self::assertStringContainsString('no longer in the discovery report', $dropped['order.invoice']);
        $slugs = array_keys($dropped);
        sort($slugs);
        self::assertSame(['order.export', 'order.get', 'order.invoice', 'order.list'], $slugs);
    }

    public function test_a_rollback_drops_a_forced_tool_whose_evidence_changed_or_when_forced_reads_are_off(): void
    {
        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        self::assertSame(0, $this->publish());
        $forcedVersion = $this->manifestArray()['version'];
        $this->publishExcluding(['order.everyone']);
        config()->set('ai-assistant.tools.exclude', []);

        // Evidence digest changed since the force was reviewed.
        $this->editOp('order.everyone', function (array $op): array {
            $op['evidence'][] = ['category' => 'authorization', 'strength' => 'weak_inference', 'statement' => 'Changed analyzer wording.', 'citations' => []];

            return $op;
        });
        $result = $this->manager()->rollback($forcedVersion, $this->actor(), true);
        self::assertStringContainsString('evidence changed', $result->dropped[0]['reason']);
        self::assertArrayNotHasKey('order.everyone', $this->toolsBySlug());

        // allow_forced_reads off: the (otherwise unchanged) forced tool is dropped too.
        $this->editOp('order.everyone', function (array $op): array {
            array_pop($op['evidence']);

            return $op;
        });
        config()->set('ai-assistant.tools.allow_forced_reads', false);
        $result = $this->manager()->rollback($forcedVersion, $this->actor(), true);
        self::assertStringContainsString('forced reads are disabled', $result->dropped[0]['reason']);

        config()->set('ai-assistant.tools.allow_forced_reads', true);
        $result = $this->manager()->rollback($forcedVersion, $this->actor());
        self::assertSame([], $result->dropped);
        self::assertTrue($this->toolsBySlug()['order.everyone']['review']['forced']);
    }

    public function test_a_rollback_after_an_app_key_rotation_is_refused(): void
    {
        $this->publishExcluding(['order.get']);
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('z', 32)));

        $this->expectException(ReviewRefused::class);
        $this->expectExceptionMessage('cannot be used');
        $this->manager()->rollback(1, $this->actor());
    }

    public function test_an_edited_history_file_is_refused_on_rollback(): void
    {
        $this->publishExcluding(['order.get']);
        $file = $this->historyDir().'/'.$this->historyFiles()[0];
        $data = json_decode((string) file_get_contents($file), true);
        $data['tools'][0]['binding']['uri'] = 'admin/users';
        file_put_contents($file, json_encode($data));

        try {
            $this->manager()->rollback(1, $this->actor());
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('modified after publication', $e->getMessage());
        }
        self::assertSame(2, $this->manifestArray()['version']);
    }

    public function test_a_rollback_without_a_report_or_to_an_unknown_version_is_refused(): void
    {
        try {
            $this->manager()->rollback(99, $this->actor());
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('not in the history', $e->getMessage());
        }

        unlink($this->reportPath());
        $this->expectException(ReviewRefused::class);
        $this->expectExceptionMessage('Discovery report not found');
        $this->manager()->rollback(1, $this->actor());
    }

    public function test_diff_between_versions_and_pending(): void
    {
        $this->publishExcluding(['order.get']);

        $lines = $this->manager()->diff()->toLines();
        self::assertSame(['- order.get (order_get)', 'skipped:', '  + order.get (excluded by tools.exclude)'], $lines);

        self::assertSame($this->manager()->diff(1, 2)->toArray(), $this->manager()->diff()->toArray());
        self::assertSame([], $this->manager()->diff(2, 2)->toArray()['added']);
        self::assertTrue($this->manager()->pendingDiff()->isEmpty());

        config()->set('ai-assistant.tools.exclude', []);
        self::assertSame(['order.get'], $this->manager()->pendingDiff()->slugs('added'));
    }

    public function test_history_lists_versions_and_journal_entries_per_slug(): void
    {
        $this->manager()->edit('order.list', ['description' => 'x'], $this->actor());
        $this->manager()->edit('order.get', ['description' => 'y'], $this->actor());

        self::assertCount(1, $this->manager()->versions());
        $entries = $this->manager()->history('order.list');
        // The v1 publish touched it too (journal records list added/removed/changed slugs).
        self::assertSame(['publish', 'edit'], array_column($entries, 'action'));
        self::assertGreaterThanOrEqual(3, count($this->manager()->history()));
    }
}
