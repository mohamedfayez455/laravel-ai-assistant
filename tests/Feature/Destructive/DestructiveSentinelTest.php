<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Destructive;

use Fixtures\GatewayShop\Models\Address;
use Fixtures\GatewayShop\Models\Comment;
use Fixtures\GatewayShop\Models\Coupon;
use Fixtures\GatewayShop\Models\Note;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use MohamedFayez\AiAssistant\Audit\Events\DestructiveBlocked;
use MohamedFayez\AiAssistant\Confirmation\DestructiveSuspensions;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Confirmation\PendingConfirmation;
use MohamedFayez\AiAssistant\Execution\DeleteSentinel;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Tests\DestructiveRuntimeTestCase;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * ADR 0015 §5: the delete sentinel blocks what it can before any SQL (hooks that hard-delete, non-soft cascades, a second
 * delete of the signed class), detects a SQL DELETE after the fact, and suspends the tool until a new sign-off.
 */
final class DestructiveSentinelTest extends DestructiveRuntimeTestCase
{
    private const SNEAKY = 'shop_destructive.destroy_sneaky_address';

    private const COMMENT = 'shop_destructive.destroy_comment';

    protected array $signed = [self::ADDRESS, self::NOTE, self::SNEAKY, self::COMMENT];

    private function suspensions(): DestructiveSuspensions
    {
        return $this->app->make(DestructiveSuspensions::class);
    }

    /**
     * Proposes and confirms the deletion of an address through the sneaky route (so a test hook decides what really happens).
     */
    private function deleteSneaky(?Address $address = null): TestResponse
    {
        $c = $this->mgr()->propose($this->toolName(self::SNEAKY), ['address' => ($address ?? $this->aliceAddress)->id], $this->ctx());

        return $this->confirmHttp($c->id, null, $this->passwordConfirmedNow());
    }

    /**
     * @return list<string>
     */
    private function deleteQueries(): array
    {
        return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $q): bool => preg_match('/^\s*delete\b/i', $q) === 1));
    }

    // ------------------------------------------------- the normal case

    public function test_a_clean_soft_delete_trips_nothing_and_leaves_the_sentinel_disarmed(): void
    {
        $events = $this->app->make('events');
        $key = 'eloquent.deleting: '.Address::class;
        self::assertFalse($events->hasListeners($key));

        $c = $this->proposeDelete();
        self::assertFalse($events->hasListeners($key), 'a proposal registers nothing');

        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertOk()->assertJsonPath('performed', 'yes');

        self::assertFalse($this->app->make(DeleteSentinel::class)->armed());
        self::assertFalse($this->suspensions()->isSuspended(self::ADDRESS));
        self::assertSame([], $this->auditLines('destructive_blocked'));
        self::assertNotNull(Address::withTrashed()->find($this->aliceAddress->id)->deleted_at);
    }

    public function test_the_listeners_exist_only_while_a_deletion_is_dispatched(): void
    {
        $during = [];
        Address::deleting(function () use (&$during): void {
            $during[] = $this->app->make('events')->hasListeners('eloquent.deleting: '.Note::class);
        });

        $this->deleteSneaky()->assertOk();

        self::assertSame([true], $during);
        self::assertFalse($this->app->make(DeleteSentinel::class)->armed());
    }

    public function test_a_hosts_own_wildcard_listener_is_not_touched(): void
    {
        $seen = [];
        $this->app->make('events')->listen('eloquent.deleting: *', function (string $event) use (&$seen): void {
            $seen[] = $event;
        });

        $this->deleteSneaky()->assertOk();

        self::assertSame(['eloquent.deleting: '.Address::class], $seen);
        $this->app->make('events')->dispatch('eloquent.deleting: Some\\Model', [new Note]);
        self::assertCount(2, $seen, 'the host listener still fires after the sentinel was removed');
    }

    // ---------------------------------------------- blocked before SQL

    public function test_a_hook_that_force_deletes_is_blocked_before_any_sql(): void
    {
        $note = Note::create(['user_id' => $this->alice->id, 'body' => 'keep me']);
        Address::deleting(static function () use ($note): void {
            Note::find($note->id)->forceDelete();
        });
        DB::connection()->enableQueryLog();

        $response = $this->deleteSneaky();
        $response->assertOk();

        self::assertSame([], $this->deleteQueries(), 'no DELETE statement was ever run');
        self::assertNotNull(Note::find($note->id), 'the note survived');
        self::assertNull(Address::find($this->aliceAddress->id)->deleted_at, 'the address was not deleted either');
        self::assertSame('server_error', $response->json('result.status'));
        self::assertSame('unknown', $response->json('performed'));

        [$line] = $this->auditLines('destructive_blocked');
        self::assertSame('force_delete', $line['violation']);
        self::assertTrue($line['blocked']);
        self::assertTrue($line['suspended']);
        self::assertSame(Address::class, $line['model']);
        self::assertSame(Note::class, $line['offender']);
        self::assertSame(self::SNEAKY, $line['slug']);
        self::assertCount(1, $this->events(DestructiveBlocked::class));
        self::assertStringContainsString('WARNING', $this->auditLog());
    }

    public function test_a_hook_that_deletes_a_model_without_soft_deletes_is_blocked(): void
    {
        $coupon = Coupon::create(['user_id' => $this->alice->id, 'code' => 'X']);
        Address::deleting(static function () use ($coupon): void {
            Coupon::find($coupon->id)->delete();
        });
        DB::connection()->enableQueryLog();

        $this->deleteSneaky()->assertOk();

        self::assertSame([], $this->deleteQueries());
        self::assertNotNull(Coupon::find($coupon->id));
        self::assertSame('non_soft_model', $this->auditLines('destructive_blocked')[0]['violation']);
        self::assertSame(Coupon::class, $this->auditLines('destructive_blocked')[0]['offender']);
    }

    public function test_a_second_delete_of_the_signed_class_is_blocked(): void
    {
        $other = Address::create(['user_id' => $this->alice->id, 'line1' => 'other']);
        $done = false;
        Address::deleting(static function () use ($other, &$done): void {
            if (! $done) {
                $done = true;
                Address::find($other->id)->delete();
            }
        });

        $this->deleteSneaky()->assertOk();

        // The hook runs before the sentinel sees the outer event, so the nested delete is the first one it counts and the
        // OUTER one is the second: blocked before its SQL (the nested row, a soft delete, had already happened).
        self::assertNull(Address::find($this->aliceAddress->id)->deleted_at);
        self::assertSame('second_delete', $this->auditLines('destructive_blocked')[0]['violation']);
        self::assertTrue($this->auditLines('destructive_blocked')[0]['blocked']);
        self::assertTrue($this->suspensions()->isSuspended(self::SNEAKY));
    }

    public function test_a_blocked_trip_suspends_the_tool_until_a_new_sign_off(): void
    {
        $note = Note::create(['user_id' => $this->alice->id, 'body' => 'x']);
        Address::deleting(static function () use ($note): void {
            Note::find($note->id)->forceDelete();
        });
        $second = Address::create(['user_id' => $this->alice->id, 'line1' => 'second']);
        $waiting = $this->mgr()->propose($this->toolName(self::SNEAKY), ['address' => $second->id], $this->ctx());

        $this->deleteSneaky()->assertOk();

        // Suspended: hidden, the marker is in the store, other tools are untouched.
        self::assertTrue($this->suspensions()->isSuspended(self::SNEAKY));
        self::assertFalse($this->suspensions()->isSuspended(self::ADDRESS));
        $slugs = array_map(static fn ($t): string => $t->slug, $this->app->make(ToolRegistry::class)->forContext($this->ctx()));
        self::assertNotContains(self::SNEAKY, $slugs);
        self::assertContains(self::ADDRESS, $slugs);

        // Its other pending confirmation is invalidated.
        $this->confirmHttp($waiting->id, null, $this->passwordConfirmedNow())->assertStatus(409)->assertJsonPath('status', 'context_changed');
        self::assertSame(PendingConfirmation::INVALIDATED, $this->store()->read($waiting->id)->state);
        self::assertContains('destructive_suspended', array_column($this->auditLines('write_refused'), 'reason'));

        // A new proposal is refused with the reason.
        try {
            $this->mgr()->propose($this->toolName(self::SNEAKY), ['address' => $second->id], $this->ctx());
            self::fail('a suspended tool cannot be proposed');
        } catch (ConfirmationRefused $e) {
            self::assertSame('context_changed', $e->status);
        }

        // Republishing does not lift it; the review list shows it.
        self::assertSame(0, $this->publish());
        self::assertTrue($this->suspensions()->isSuspended(self::SNEAKY));
        $states = [];
        foreach ($this->manager()->items(['destructive']) as $item) {
            $states[$item->slug] = $item->destructive['state'] ?? null;
        }
        self::assertSame('suspended', $states[self::SNEAKY]);
        self::assertSame('signed_off', $states[self::ADDRESS]);

        // A new sign-off lifts it.
        self::assertSame(0, $this->review('enable', self::SNEAKY, ['--destructive' => true, '--reason' => self::REASON, '--yes' => true]));
        self::assertFalse($this->suspensions()->isSuspended(self::SNEAKY));
        $slugs = array_map(static fn ($t): string => $t->slug, $this->app->make(ToolRegistry::class)->forContext($this->ctx()));
        self::assertContains(self::SNEAKY, $slugs);
    }

    // -------------------------------------------------- detected after

    public function test_a_sql_delete_inside_a_hook_is_detected_and_suspends_the_tool(): void
    {
        Address::deleting(function (Address $address): void {
            DB::table('addresses')->where('id', $address->id)->delete();
        });

        $response = $this->deleteSneaky();
        $response->assertOk();

        // It cannot be undone: the row is gone. It is reported, not prevented.
        self::assertNull(Address::withTrashed()->find($this->aliceAddress->id));

        [$line] = $this->auditLines('destructive_blocked');
        self::assertSame('sql_delete', $line['violation']);
        self::assertFalse($line['blocked']);
        self::assertSame('addresses', $line['table']);
        self::assertTrue($line['suspended']);
        self::assertTrue($this->suspensions()->isSuspended(self::SNEAKY));
        $event = $this->events(DestructiveBlocked::class)[0];
        self::assertSame($line['confirmation_id'], $event->confirmation->id);
        self::assertSame('destructive', $event->confirmation->kind);
    }

    public function test_a_delete_on_an_ignored_table_is_not_a_violation(): void
    {
        DB::statement('create table if not exists sessions (id integer primary key)');
        Address::deleting(static function (): void {
            DB::table('sessions')->where('id', 1)->delete();
        });

        $this->deleteSneaky()->assertOk();

        self::assertSame([], $this->auditLines('destructive_blocked'));
        self::assertFalse($this->suspensions()->isSuspended(self::SNEAKY));
        self::assertNotNull(Address::withTrashed()->find($this->aliceAddress->id)->deleted_at);
    }

    // ------------------------------------------------------ allowed

    public function test_a_soft_deleting_cascade_is_allowed_and_counted(): void
    {
        $note = Note::create(['user_id' => $this->alice->id, 'body' => 'child']);
        Address::deleting(static function () use ($note): void {
            Note::find($note->id)->delete();
        });

        $this->deleteSneaky()->assertOk()->assertJsonPath('performed', 'yes');

        self::assertNotNull(Address::withTrashed()->find($this->aliceAddress->id)->deleted_at);
        self::assertNotNull(Note::withTrashed()->find($note->id)->deleted_at);
        self::assertSame([], $this->auditLines('destructive_blocked'));
        self::assertSame([Note::class => 1], $this->auditLines('write_executed')[0]['cascaded']);
        self::assertFalse($this->suspensions()->isSuspended(self::SNEAKY));
    }

    public function test_the_comment_route_with_a_cascade_note_runs_without_a_violation(): void
    {
        $comment = Comment::create(['user_id' => $this->alice->id, 'body' => 'parent']);
        $reply = Comment::create(['user_id' => $this->alice->id, 'parent_id' => $comment->id, 'body' => 'reply']);

        $c = $this->mgr()->propose($this->toolName(self::COMMENT), ['comment' => $comment->id], $this->ctx());
        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertOk()->assertJsonPath('performed', 'yes');

        self::assertNotNull(Comment::withTrashed()->find($comment->id)->deleted_at);
        self::assertNotNull(Comment::withTrashed()->find($reply->id)->deleted_at);
        self::assertSame([], $this->auditLines('destructive_blocked'));
        self::assertFalse($this->suspensions()->isSuspended(self::COMMENT));
    }

    // ----------------------------------------------------- rollback

    public function test_a_rollback_drops_a_suspended_destructive_tool(): void
    {
        $signed = max(array_map(static fn (string $f): int => (int) substr($f, 1), $this->historyFiles()));
        self::assertSame(0, $this->publish());

        $this->suspensions()->suspend(self::ADDRESS, 'sql_delete');

        try {
            $this->manager()->rollback($signed, $this->actor());
            self::fail('the rollback must refuse a suspended destructive tool');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('suspended', $e->getMessage());
        }

        // Signing it off again lifts the suspension, and the rollback keeps it.
        self::assertSame(0, $this->review('enable', self::ADDRESS, ['--destructive' => true, '--reason' => self::REASON, '--yes' => true]));
        $this->manager()->rollback($signed, $this->actor());
        self::assertArrayHasKey(self::ADDRESS, $this->toolsBySlug());
    }
}
