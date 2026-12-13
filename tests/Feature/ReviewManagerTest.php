<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Support\Facades\Event;
use MohamedFayez\AiAssistant\Audit\Events\ReviewActionRecorded;
use MohamedFayez\AiAssistant\Audit\Events\ToolsPublished;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Review\ReviewActor;
use MohamedFayez\AiAssistant\Review\ReviewManager;
use MohamedFayez\AiAssistant\Tests\ReviewTestCase;

final class ReviewManagerTest extends ReviewTestCase
{
    /**
     * @return array<string, mixed>
     */
    private function overrides(): array
    {
        return json_decode((string) file_get_contents($this->overridesPath()), true)['overrides'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function journal(): array
    {
        $file = $this->historyDir().'/journal.jsonl';

        return array_map(static fn (string $l): array => json_decode($l, true), is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : []);
    }

    public function test_enable_pins_the_fingerprint_and_publishes_under_auto_enable_off(): void
    {
        $this->manager()->enable('order.get', $this->actor(), 'allow it');
        $o = $this->overrides()['order.get'];

        self::assertTrue($o['enabled']);
        self::assertSame($this->fp('order.get'), $o['fingerprint']);
        self::assertSame('tester', $o['reviewed_by']);
        self::assertSame('allow it', $o['note']);

        config()->set('ai-assistant.tools.auto_enable_reads', false);
        self::assertSame(0, $this->publish());
        self::assertSame(['order.get'], array_keys($this->toolsBySlug()));
    }

    public function test_enable_refuses_a_non_read_ok_op_and_points_to_force(): void
    {
        $this->expectException(ReviewRefused::class);
        $this->expectExceptionMessage('Use force');

        $this->manager()->enable('order.everyone', $this->actor());
    }

    public function test_actions_on_writes_and_unknown_slugs_are_refused(): void
    {
        foreach ([['order.create', 'not a read'], ['nope.nope', 'Unknown operation']] as [$slug, $message]) {
            try {
                $this->manager()->edit($slug, ['description' => 'x'], $this->actor());
                self::fail('Expected ReviewRefused');
            } catch (ReviewRefused $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        self::assertFileDoesNotExist($this->overridesPath());
    }

    public function test_disable_writes_a_plain_disable_that_unpublishes_and_drops_a_force(): void
    {
        $this->manager()->forceEnable('order.everyone', 'Rows are tenant scoped by a global scope.', $this->actor());
        $this->manager()->disable('order.everyone', $this->actor());

        self::assertSame(['enabled' => false, 'reviewed_by' => 'tester'], array_intersect_key($this->overrides()['order.everyone'], ['enabled' => 1, 'reviewed_by' => 1]));
        self::assertArrayNotHasKey('force_enable', $this->overrides()['order.everyone']);

        $this->manager()->disable('order.get', $this->actor());
        self::assertSame(0, $this->publish());
        self::assertSame('disabled by review override', $this->skipped()['order.get']);
    }

    public function test_edit_sets_and_unsets_fields_and_validates(): void
    {
        $m = $this->manager();
        $m->edit('order.list', ['name' => 'my_orders', 'description' => 'Mine.', 'parameters' => ['status' => 'open|closed']], $this->actor());
        $o = $this->overrides()['order.list'];

        self::assertSame('my_orders', $o['name']);
        self::assertSame(['status' => ['description' => 'open|closed']], $o['parameters']);
        self::assertSame(0, $this->publish());
        self::assertSame('my_orders', $this->toolsBySlug()['order.list']['name']);

        $m->edit('order.list', ['name' => null, 'parameters' => ['status' => null]], $this->actor());
        self::assertArrayNotHasKey('name', $this->overrides()['order.list']);
        self::assertArrayNotHasKey('parameters', $this->overrides()['order.list']);

        $m->edit('order.list', ['description' => null], $this->actor());
        self::assertArrayNotHasKey('order.list', $this->overrides());

        $before = (string) file_get_contents($this->overridesPath());
        foreach ([['name' => 'bad name'], ['description' => str_repeat('x', 1025)], ['parameters' => ['nope' => 'x']]] as $bad) {
            try {
                $m->edit('order.list', $bad, $this->actor());
                self::fail('Expected InvalidOverrides');
            } catch (InvalidOverrides) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame($before, (string) file_get_contents($this->overridesPath()));
    }

    public function test_a_developer_name_cannot_duplicate_another(): void
    {
        $this->manager()->edit('order.list', ['name' => 'same'], $this->actor());

        $this->expectException(InvalidOverrides::class);
        $this->manager()->edit('order.get', ['name' => 'SAME'], $this->actor());
    }

    public function test_force_enforces_every_gate_up_front(): void
    {
        $reason = 'Rows are tenant scoped by a global scope.';
        $cases = [
            'already read_ok' => ['order.get', $reason, 'already read_ok'],
            'a write' => ['order.create', $reason, 'not a read'],
            'a short reason' => ['order.everyone', 'short', 'at least 20'],
        ];

        foreach ($cases as $label => [$slug, $why, $message]) {
            try {
                $this->manager()->forceEnable($slug, $why, $this->actor());
                self::fail($label.': expected ReviewRefused');
            } catch (ReviewRefused $e) {
                self::assertStringContainsString($message, $e->getMessage(), $label);
            }
        }

        $this->editOp('order.legacy', function (array $op): array {
            $op['has_conflict'] = true;

            return $op;
        });
        try {
            $this->manager()->forceEnable('order.legacy', $reason, $this->actor());
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('conflict', $e->getMessage());
        }

        config()->set('ai-assistant.tools.allow_forced_reads', false);
        try {
            $this->manager()->forceEnable('order.everyone', $reason, $this->actor());
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('allow_forced_reads', $e->getMessage());
        }

        config()->set('ai-assistant.tools.allow_forced_reads', true);
        config()->set('app.key', '');
        try {
            $this->manager()->forceEnable('order.everyone', $reason, $this->actor());
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('app.key', $e->getMessage());
        }

        self::assertFileDoesNotExist($this->overridesPath());
    }

    public function test_force_then_publish_then_unforce(): void
    {
        $this->manager()->forceEnable('order.everyone', '  Rows are tenant scoped by a global scope.  ', $this->actor());
        $o = $this->overrides()['order.everyone'];

        self::assertSame('Rows are tenant scoped by a global scope.', $o['force_enable']['reason']);
        self::assertSame($this->digest('order.everyone'), $o['force_enable']['evidence_digest']);

        self::assertSame(0, $this->publish());
        self::assertTrue($this->toolsBySlug()['order.everyone']['review']['forced']);

        $this->manager()->revokeForce('order.everyone', $this->actor());
        self::assertArrayNotHasKey('order.everyone', $this->overrides());
        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey('order.everyone', $this->toolsBySlug());
    }

    public function test_a_stale_override_cannot_be_silently_re_pinned_by_another_edit_only_accept_does(): void
    {
        $stale = $this->fp('order.list');
        $stale['query_params'][] = ['name' => 'old', 'required' => false, 'type' => 'string'];
        $this->writeOverrides(['order.list' => [
            'description' => 'Reviewed against the old route.',
            'parameters' => ['old' => ['description' => 'Gone param.'], 'status' => ['description' => 'open or closed']],
            'fingerprint' => $stale,
        ]]);

        try {
            $this->manager()->edit('order.list', ['name' => 'sneaky'], $this->actor());
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('ai:review accept order.list', $e->getMessage());
        }

        $item = $this->manager()->item('order.list');
        self::assertSame('stale', $item->overrideStatus);
        self::assertSame(['old'], $item->droppedParameters);
        self::assertSame(['query param removed: old'], $item->fingerprintDiff);

        $this->manager()->accept('order.list', $this->actor());
        $o = $this->overrides()['order.list'];

        self::assertSame(['status' => ['description' => 'open or closed']], $o['parameters']);
        self::assertSame($this->fp('order.list'), $o['fingerprint']);
        self::assertSame('fresh', $this->manager()->item('order.list')->overrideStatus);
        self::assertSame(0, $this->publish());
        self::assertSame('Reviewed against the old route.', $this->toolsBySlug()['order.list']['description']);
    }

    public function test_accept_re_pins_the_evidence_digest_of_a_forced_read(): void
    {
        $force = $this->forceOverride();
        $force['force_enable']['evidence_digest'] = 'sha256:'.str_repeat('1', 64);
        $this->writeOverrides(['order.everyone' => $force]);

        self::assertSame('stale', $this->manager()->item('order.everyone')->overrideStatus);
        $this->manager()->accept('order.everyone', $this->actor());

        self::assertSame($this->digest('order.everyone'), $this->overrides()['order.everyone']['force_enable']['evidence_digest']);
        self::assertSame('fresh', $this->manager()->item('order.everyone')->overrideStatus);
    }

    public function test_move_re_keys_an_orphaned_override_which_stays_stale_until_accept(): void
    {
        $this->writeOverrides(['order.old' => ['description' => 'Moved.', 'fingerprint' => $this->fp('order.list')]]);

        self::assertSame('orphaned', $this->manager()->item('order.old')->overrideStatus);

        try {
            $this->manager()->move('order.old', 'nope.nope', $this->actor());
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused) {
            $this->addToAssertionCount(1);
        }

        $this->manager()->move('order.old', 'order.get', $this->actor());

        self::assertSame(['order.get'], array_keys($this->overrides()));
        self::assertSame('stale', $this->manager()->item('order.get')->overrideStatus);

        $this->manager()->accept('order.get', $this->actor());
        self::assertSame('fresh', $this->manager()->item('order.get')->overrideStatus);
    }

    public function test_move_refuses_a_slug_that_still_exists(): void
    {
        $this->manager()->edit('order.list', ['description' => 'x'], $this->actor());

        $this->expectException(ReviewRefused::class);
        $this->manager()->move('order.list', 'order.get', $this->actor());
    }

    public function test_reset_and_prune_orphaned(): void
    {
        $this->writeOverrides([
            'order.old' => ['enabled' => false],
            'order.gone' => ['enabled' => false],
            'order.list' => ['enabled' => false],
        ]);

        self::assertSame(['order.gone', 'order.old'], $this->manager()->pruneOrphaned($this->actor()));
        self::assertSame(['order.list'], array_keys($this->overrides()));

        $this->manager()->reset('order.list', $this->actor());
        self::assertSame([], $this->overrides());

        $this->expectException(ReviewRefused::class);
        $this->manager()->reset('order.list', $this->actor());
    }

    public function test_items_are_exception_first_and_filterable(): void
    {
        $this->writeOverrides([
            'order.get' => ['description' => 'x', 'fingerprint' => ['uri' => 'x'] + $this->fp('order.get')],
            'order.everyone' => $this->forceOverride(),
            'order.list' => ['name' => 'my_list', 'fingerprint' => $this->fp('order.list')],
            'order.old' => ['enabled' => false],
        ]);

        $slugs = array_map(static fn ($i): string => $i->slug, $this->manager()->items());
        // needs review (stale, orphaned), forced, candidate, overridden
        self::assertSame(['order.get', 'order.old', 'order.everyone', 'order.count', 'order.legacy', 'order.summary', 'order.list'], $slugs);

        self::assertGreaterThan(count($slugs), count($this->manager()->items([], true)));
        self::assertSame(['order.everyone'], array_map(static fn ($i): string => $i->slug, $this->manager()->items(['forced'])));
        self::assertSame(['order.get', 'order.old'], array_map(static fn ($i): string => $i->slug, $this->manager()->items(['stale', 'orphaned'])));
        self::assertTrue($this->manager()->item('order.everyone')->forced);
    }

    // ------------------------------------------------------------------ audit

    public function test_every_mutating_action_journals_and_dispatches_with_actor_and_before_after(): void
    {
        $events = [];
        Event::listen(ReviewActionRecorded::class, function (ReviewActionRecorded $e) use (&$events): void {
            $events[] = $e->record;
        });

        $by = ReviewActor::cli('jane');
        $this->manager()->edit('order.list', ['description' => 'First.'], $by, 'note one');
        $this->manager()->edit('order.list', ['description' => 'Second.'], $by);
        $this->manager()->reset('order.list', $by);

        self::assertCount(3, $events);
        self::assertSame(['edit', 'order.list', 'jane', 'cli', false, 'note one'], [$events[0]['action'], $events[0]['slug'], $events[0]['actor'], $events[0]['actor_source'], $events[0]['actor_verified'], $events[0]['note']]);
        self::assertSame([null, 'First.'], $events[0]['changes']['description']);
        self::assertSame(['First.', 'Second.'], $events[1]['changes']['description']);
        self::assertSame(['Second.', null], $events[2]['changes']['description']);

        $lines = array_values(array_filter($this->journal(), static fn (array $l): bool => $l['type'] === 'review_action'));
        self::assertSame(['edit', 'edit', 'reset'], array_column($lines, 'action'));
        self::assertSame('jane', $lines[0]['actor']);
    }

    public function test_a_host_actor_is_marked_verified(): void
    {
        $events = [];
        Event::listen(ReviewActionRecorded::class, function (ReviewActionRecorded $e) use (&$events): void {
            $events[] = $e->record;
        });

        $this->manager()->disable('order.list', ReviewActor::fromUser($this->alice, 'web'));

        self::assertSame(['user:'.$this->alice->id.'@web', 'host', true], [$events[0]['actor'], $events[0]['actor_source'], $events[0]['actor_verified']]);
    }

    public function test_publish_journals_and_dispatches_tools_published(): void
    {
        $events = [];
        Event::listen(ToolsPublished::class, function (ToolsPublished $e) use (&$events): void {
            $events[] = $e->record;
        });

        config()->set('ai-assistant.tools.exclude', ['order.get']);
        $this->manager()->publish($this->actor());

        self::assertSame(['publish', 2, 1, ['order.get']], [$events[0]['action'], $events[0]['version'], $events[0]['parent_version'], $events[0]['removed']]);
        self::assertSame('tester', $events[0]['actor']);
        $journal = $this->journal();
        $last = end($journal);
        self::assertSame('tools_published', $last['type']);
        self::assertSame($events[0]['manifest_hash'], $last['manifest_hash']);
        self::assertStringNotContainsString('secret', json_encode($last));
    }

    public function test_an_unwritable_journal_fails_the_action_and_changes_nothing(): void
    {
        file_put_contents($this->dir.'/blocker', 'a file, not a directory');
        config()->set('ai-assistant.review.history_path', $this->dir.'/blocker/history');
        $manifest = (string) file_get_contents($this->manifestPath());

        try {
            $this->manager()->edit('order.list', ['description' => 'x'], $this->actor());
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('journal', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->overridesPath());

        config()->set('ai-assistant.tools.exclude', ['order.get']);
        try {
            $this->manager()->publish($this->actor());
            self::fail('Expected ReviewRefused');
        } catch (ReviewRefused) {
            $this->addToAssertionCount(1);
        }
        self::assertSame($manifest, (string) file_get_contents($this->manifestPath()));
    }

    public function test_a_throwing_log_channel_or_listener_does_not_fail_the_action(): void
    {
        config()->set('ai-assistant.audit.enabled', true);
        config()->set('ai-assistant.audit.channel', 'no-such-channel');
        Event::listen(ReviewActionRecorded::class, static function (): void {
            throw new \RuntimeException('listener blew up');
        });
        Event::listen(ToolsPublished::class, static function (): void {
            throw new \RuntimeException('listener blew up');
        });

        $this->manager()->edit('order.list', ['description' => 'x'], $this->actor());
        config()->set('ai-assistant.tools.exclude', ['order.get']);
        $result = $this->manager()->publish($this->actor());

        self::assertTrue($result->written);
        self::assertArrayHasKey('order.list', $this->overrides());
    }

    // ------------------------------------------------------------ octane / API

    public function test_review_manager_resolves_to_independent_instances_and_the_facade_exposes_it(): void
    {
        self::assertNotSame($this->manager(), $this->manager());
        self::assertInstanceOf(ReviewManager::class, AiAssistant::review());
        self::assertNotSame(AiAssistant::review(), AiAssistant::review());
    }
}
