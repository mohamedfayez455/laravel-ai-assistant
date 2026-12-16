<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Destructive;

use Carbon\Carbon;
use Fixtures\GatewayShop\Models\Address;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Audit\Events\WriteExecuted;
use MohamedFayez\AiAssistant\Audit\Events\WriteExpired;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Confirmation\PendingConfirmation;
use MohamedFayez\AiAssistant\Tests\DestructiveRuntimeTestCase;

/**
 * ADR 0015 §3-4: proposing a deletion in a chat, then confirming it over HTTP after a fresh password confirmation.
 */
final class DestructiveConfirmationFlowTest extends DestructiveRuntimeTestCase
{
    public function test_a_soft_delete_end_to_end_through_a_chat_a_423_and_a_confirm_after_the_password(): void
    {
        $body = $this->chat('Please delete my old address', [[$this->toolName(), ['address' => $this->aliceAddress->id]]]);

        // The proposal changed nothing and tells the UI what it needs.
        self::assertNull(Address::find($this->aliceAddress->id)->deleted_at);
        self::assertCount(1, $body['pending_confirmations']);
        $pending = $body['pending_confirmations'][0];
        self::assertSame('destructive', $pending['kind']);
        self::assertTrue($pending['requires_password_confirmation']);
        self::assertFalse($pending['password_confirmed']);
        self::assertSame(['model' => 'Address', 'param' => 'address', 'key' => (string) $this->aliceAddress->id], $pending['target']);
        self::assertSame('Delete address', $pending['title']);
        self::assertSame('DELETE shop/addresses/'.$this->aliceAddress->id.' — archive Address', $pending['summary']);
        self::assertSame('DELETE', $pending['method']);
        self::assertSame(['address' => $this->aliceAddress->id], $pending['payload']);

        // The model is told, without an id, that nothing happened yet.
        $result = json_decode($this->llm->requests[1]->messages[2]->content[0]['content'], true);
        self::assertSame('pending_confirmation', $result['status']);
        self::assertFalse($result['ok']);
        self::assertSame('Not done yet. The user must confirm this deletion in the application with their password. Do not say it was deleted.', $result['message']);
        self::assertSame($pending['summary'], $result['summary']);
        self::assertSame(1, $result['pending_count']);
        self::assertStringNotContainsString($pending['id'], json_encode($result));

        // No password confirmation yet: 423 with the exact body, and the record stays pending.
        $response = $this->confirmHttp($pending['id']);
        $response->assertStatus(423)->assertExactJson([
            'message' => 'Password confirmation required.',
            'status' => 'password_confirmation_required',
            'confirmation_id' => $pending['id'],
            'password_timeout' => 900,
            'password_confirm_url' => null,
        ]);
        self::assertSame(PendingConfirmation::PENDING, $this->store()->read($pending['id'])->state);
        self::assertNull(Address::find($this->aliceAddress->id)->deleted_at);

        // After the password: the real DELETE ran, the row is soft-deleted (present, with deleted_at).
        $response = $this->confirmHttp($pending['id'], null, $this->passwordConfirmedNow(30));
        $response->assertOk();
        self::assertSame('yes', $response->json('performed'));
        self::assertSame('executed', $response->json('result.status'));
        self::assertSame('destructive', $response->json('confirmation.kind'));

        $row = Address::withTrashed()->find($this->aliceAddress->id);
        self::assertNotNull($row);
        self::assertNotNull($row->deleted_at);
        self::assertNull(Address::find($this->aliceAddress->id));
        self::assertNull(Address::find($this->bobAddress->id)->deleted_at);

        // Audit lines carry the destructive fields (and the plain target key, the owner's decision).
        $id = (string) $this->aliceAddress->id;
        [$proposed] = $this->auditLines('write_proposed');
        self::assertSame('destructive', $proposed['kind']);
        self::assertSame(Address::class, $proposed['model']);
        self::assertSame($id, $proposed['target_key']);
        self::assertSame('ai-assistant.destructive', $proposed['ability']);
        [$confirmed] = $this->auditLines('write_confirmed');
        self::assertSame('destructive', $confirmed['kind']);
        self::assertSame($id, $confirmed['target_key']);
        self::assertGreaterThanOrEqual(30, $confirmed['password_confirmed_age_s']);
        self::assertLessThan(40, $confirmed['password_confirmed_age_s']);
        [$executed] = $this->auditLines('write_executed');
        self::assertSame('destructive', $executed['kind']);
        self::assertSame('yes', $executed['performed']);
        self::assertSame([], $executed['cascaded']);
        self::assertArrayNotHasKey('payload', $proposed);

        // The refused attempt was audited with its reason.
        self::assertContains('password_confirmation_required', array_column($this->auditLines('write_refused'), 'reason'));
        self::assertCount(1, $this->events(WriteExecuted::class));
    }

    public function test_the_confirmation_view_of_a_pending_deletion_tells_the_ui_when_the_password_is_fresh(): void
    {
        $c = $this->proposeDelete();

        $this->actingAs($this->alice)->getJson('http://localhost/ai-assistant/confirmations/'.$c->id)
            ->assertOk()->assertJsonPath('confirmation.password_confirmed', false)->assertJsonPath('confirmation.kind', 'destructive');

        $this->actingAs($this->alice)->withSession($this->passwordConfirmedNow(5))->getJson('http://localhost/ai-assistant/confirmations/'.$c->id)
            ->assertOk()->assertJsonPath('confirmation.password_confirmed', true);

        // A stale confirmation is not fresh.
        $this->actingAs($this->alice)->withSession($this->passwordConfirmedNow(901))->getJson('http://localhost/ai-assistant/confirmations/'.$c->id)
            ->assertOk()->assertJsonPath('confirmation.password_confirmed', false);
    }

    public function test_a_password_confirmation_older_than_the_window_is_a_423_and_the_window_is_configurable(): void
    {
        $c = $this->proposeDelete();

        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow(901))->assertStatus(423)->assertJsonPath('status', 'password_confirmation_required');
        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow(899))->assertOk();

        // A longer window is honoured (up to the clamp).
        config()->set('ai-assistant.destructive.password_timeout', 2000);
        $again = $this->proposeDelete(Address::create(['user_id' => $this->alice->id, 'line1' => 'second']));
        $this->confirmHttp($again->id, null, $this->passwordConfirmedNow(1500))->assertOk();
    }

    public function test_the_window_is_clamped_and_independent_of_the_laravel_password_timeout(): void
    {
        config()->set('auth.password_timeout', 100000);
        $c = $this->proposeDelete();

        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow(1000))->assertStatus(423);

        config()->set('ai-assistant.destructive.password_timeout', 100000);
        // Clamped to an hour: 1000 s is fine, 3601 s is not.
        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow(3601))->assertStatus(423)->assertJsonPath('password_timeout', 3600);
        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow(1000))->assertOk();
    }

    public function test_a_timestamp_in_the_future_or_garbage_is_not_a_confirmation(): void
    {
        $c = $this->proposeDelete();

        foreach ([Carbon::now()->getTimestamp() + 3600, 'yesterday', true, -5, ['x']] as $value) {
            $this->confirmHttp($c->id, null, ['auth.password_confirmed_at' => $value])->assertStatus(423);
        }

        // A string of digits is accepted (some session drivers return it so).
        $this->confirmHttp($c->id, null, ['auth.password_confirmed_at' => (string) Carbon::now()->getTimestamp()])->assertOk();
    }

    public function test_the_423_carries_the_password_confirm_url_when_the_route_exists(): void
    {
        Route::get('/user/confirm-password', fn () => 'confirm')->name('password.confirm');
        $this->app['router']->getRoutes()->refreshNameLookups();
        $c = $this->proposeDelete();

        $this->confirmHttp($c->id)->assertStatus(423)->assertJsonPath('password_confirm_url', 'http://localhost/user/confirm-password');
    }

    public function test_the_session_key_is_configurable(): void
    {
        config()->set('ai-assistant.destructive.session_key', 'sudo.at');
        $c = $this->proposeDelete();

        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertStatus(423);
        $this->confirmHttp($c->id, null, ['sudo.at' => Carbon::now()->getTimestamp()])->assertOk();
    }

    public function test_an_expired_deletion_answers_410_not_423_and_the_ttl_is_the_shorter_one(): void
    {
        $c = $this->proposeDelete();
        self::assertSame(300, $c->expiresAt - $c->createdAt);

        config()->set('ai-assistant.destructive.ttl', 5000);
        $other = $this->proposeDelete(Address::create(['user_id' => $this->alice->id, 'line1' => 'second']));
        self::assertSame((int) config('ai-assistant.confirmations.ttl'), $other->expiresAt - $other->createdAt);

        Carbon::setTestNow(Carbon::now()->addSeconds(301));
        // No password confirmation in the session: expired still wins.
        $this->confirmHttp($c->id)->assertStatus(410)->assertJsonPath('status', 'expired');
        self::assertSame(PendingConfirmation::EXPIRED, $this->store()->read($c->id)->state);
        self::assertCount(1, $this->events(WriteExpired::class));
        self::assertSame('destructive', $this->auditLines('write_expired')[0]['kind']);
    }

    public function test_another_user_gets_404_not_423(): void
    {
        $c = $this->proposeDelete();

        $this->confirmHttp($c->id, $this->bob)->assertStatus(404)->assertJsonPath('status', 'not_found');
        $this->confirmHttp($c->id, $this->bob, $this->passwordConfirmedNow())->assertStatus(404);
        self::assertSame(PendingConfirmation::PENDING, $this->store()->read($c->id)->state);
    }

    public function test_a_replay_returns_the_stored_outcome_with_one_update(): void
    {
        $c = $this->proposeDelete();
        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertOk();

        DB::connection()->enableQueryLog();
        // Replays answer without any check (no password needed) and dispatch nothing.
        $replay = $this->confirmHttp($c->id);
        $replay->assertOk();
        self::assertSame('executed', $replay->json('result.status'));

        $writes = array_filter(DB::getQueryLog(), static fn (array $q): bool => preg_match('/^(update|delete|insert)/i', $q['query']) === 1);
        self::assertSame([], array_values($writes));
        self::assertTrue($replay->json('replayed'));
    }

    public function test_the_hourly_confirm_cap_counts_at_claim_time_and_leaves_the_record_pending(): void
    {
        config()->set('ai-assistant.destructive.confirms_per_hour', 2);
        $addresses = [];
        for ($i = 0; $i < 3; $i++) {
            $addresses[] = Address::create(['user_id' => $this->alice->id, 'line1' => 'extra '.$i]);
        }
        $ids = array_map(fn (Address $a): string => $this->proposeDelete($a)->id, $addresses);

        // 423 retries do not consume the allowance.
        for ($i = 0; $i < 5; $i++) {
            $this->confirmHttp($ids[0])->assertStatus(423);
        }

        $this->confirmHttp($ids[0], null, $this->passwordConfirmedNow())->assertOk();
        $this->confirmHttp($ids[1], null, $this->passwordConfirmedNow())->assertOk();

        $this->confirmHttp($ids[2], null, $this->passwordConfirmedNow())->assertStatus(429)->assertJsonPath('status', 'too_many_destructive');
        self::assertSame(PendingConfirmation::PENDING, $this->store()->read($ids[2])->state);
        self::assertNull(Address::find($addresses[2]->id)->deleted_at);
        self::assertContains('too_many_destructive', array_column($this->auditLines('write_refused'), 'reason'));
    }

    public function test_switching_the_tier_off_refuses_with_503_and_changes_nothing(): void
    {
        $c = $this->proposeDelete();

        config()->set('ai-assistant.tools.allow_destructive', false);
        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertStatus(503)->assertJsonPath('status', 'destructive_disabled');
        self::assertSame(PendingConfirmation::PENDING, $this->store()->read($c->id)->state);

        config()->set('ai-assistant.tools.allow_destructive', true);
        config()->set('ai-assistant.audit.enabled', false);
        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertStatus(503)->assertJsonPath('status', 'destructive_disabled');

        config()->set('ai-assistant.audit.enabled', true);
        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertOk();
    }

    public function test_proposing_with_the_tier_off_says_so(): void
    {
        config()->set('ai-assistant.tools.allow_destructive', false);

        $this->expectExceptionObject(new ConfirmationRefused('destructive_disabled'));
        $this->proposeDelete();
    }

    public function test_a_pending_deletion_survives_a_republish_only_when_the_tool_is_unchanged(): void
    {
        $c = $this->proposeDelete();
        self::assertSame(0, $this->publish());

        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertOk();
    }

    public function test_the_hostile_payload_cannot_reach_the_delete(): void
    {
        $c = $this->proposeDelete();

        // No payload on the confirm endpoint, ever.
        $this->actingAs($this->alice)->withSession($this->passwordConfirmedNow())->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson('http://localhost/ai-assistant/confirmations/'.$c->id, ['address' => $this->bobAddress->id])
            ->assertStatus(422)->assertJsonPath('status', 'payload_not_accepted');
        self::assertNull(Address::find($this->bobAddress->id)->deleted_at);
    }
}
