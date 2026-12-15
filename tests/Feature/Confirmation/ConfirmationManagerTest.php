<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Confirmation;

use Carbon\Carbon;
use Fixtures\GatewayShop\Models\Order;
use Fixtures\GatewayShop\Models\User;
use Illuminate\Support\Facades\Cache;
use MohamedFayez\AiAssistant\Audit\Events\WriteCancelled;
use MohamedFayez\AiAssistant\Audit\Events\WriteConfirmed;
use MohamedFayez\AiAssistant\Audit\Events\WriteExecuted;
use MohamedFayez\AiAssistant\Audit\Events\WriteExpired;
use MohamedFayez\AiAssistant\Audit\Events\WriteProposed;
use MohamedFayez\AiAssistant\Audit\Events\WriteRefused;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Confirmation\PendingConfirmation;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Tests\ConfirmationTestCase;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * ConfirmationManager (ADR 0013 §3-§4): proposals, the binding checks, the state machine and the
 * exactly-once claim, against the real GatewayShop write routes. `counter_increment` is non-idempotent,
 * so the counter IS the dispatch count.
 */
final class ConfirmationManagerTest extends ConfirmationTestCase
{
    private function refusal(callable $action): ConfirmationRefused
    {
        try {
            $action();
        } catch (ConfirmationRefused $e) {
            return $e;
        }

        self::fail('Expected a ConfirmationRefused.');
    }

    // ---------------------------------------------------------------- propose

    public function test_propose_stores_the_canonical_payload_and_executes_nothing(): void
    {
        $c = $this->mgr()->propose('shop_write_update', ['order' => '12', 'note' => 'Leave at door'], $this->ctx(), 'chat1');

        self::assertSame(PendingConfirmation::PENDING, $c->state);
        self::assertSame(['order' => 12, 'note' => 'Leave at door'], $c->payload);
        self::assertSame('PATCH', $c->method);
        self::assertSame('shop/orders/12', $c->path);
        self::assertSame('Shop write update', $c->title);
        self::assertSame('PATCH shop/orders/12 — note', $c->summary);
        self::assertSame([['name' => 'note', 'value' => 'Leave at door', 'description' => $c->fields[0]['description']]], $c->fields);
        self::assertSame($c->createdAt + 600, $c->expiresAt);
        self::assertSame(['class' => User::class, 'id' => (string) $this->alice->id], $c->user);
        self::assertSame(1, preg_match('/^[0-9a-f]{32}$/', $c->id));
        self::assertSame('http://localhost', $c->origin);
        self::assertCount(1, $this->events(WriteProposed::class));
        self::assertSame($c->id, $this->events(WriteProposed::class)[0]->confirmation->id);
        // Nothing ran.
        self::assertSame('open', Order::query()->find($this->aliceOrder->id)->status);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidInputs(): array
    {
        return [
            'unknown field' => [['order' => 1, 'role' => 'admin']],
            'method spoof' => [['order' => 1, '_method' => 'DELETE']],
            'csrf token' => [['order' => 1, '_token' => 'x']],
            'credential name' => [['order' => 1, 'password' => 'x']],
            'array value' => [['order' => 1, 'note' => ['a']]],
            'crlf' => [['order' => 1, 'note' => "a\r\nX-Evil: 1"]],
            'path traversal' => [['order' => '../1']],
            'missing path argument' => [['note' => 'x']],
            'wrong type' => [['order' => 'abc']],
        ];
    }

    /**
     * @dataProvider invalidInputs
     *
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('invalidInputs')]
    public function test_invalid_input_is_refused_and_nothing_is_stored(array $input): void
    {
        $e = $this->refusal(fn () => $this->mgr()->propose('shop_write_update', $input, $this->ctx()));

        self::assertSame('invalid_arguments', $e->status);
        self::assertSame(422, $e->httpStatus());
        self::assertSame([], $this->mgr()->pending($this->ctx()));
        self::assertSame('invalid_arguments', $this->events(WriteRefused::class)[0]->record['reason']);
    }

    public function test_an_oversize_payload_is_refused(): void
    {
        config()->set('ai-assistant.confirmations.max_payload_bytes', 40);

        $e = $this->refusal(fn () => $this->mgr()->propose('shop_write_update', ['order' => 1, 'note' => str_repeat('x', 200)], $this->ctx()));

        self::assertSame('payload_too_large', $e->status);
        self::assertSame([], $this->mgr()->pending($this->ctx()));
    }

    public function test_only_published_write_tools_can_be_proposed(): void
    {
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->propose('order_list', [], $this->ctx()))->status);
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->propose('nope', [], $this->ctx()))->status);
        // A tool of the token guard is not offered to a web context.
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->propose('api_shop_order_create', ['total' => 5], $this->ctx()))->status);
    }

    public function test_the_same_proposal_in_one_chat_is_deduplicated(): void
    {
        $a = $this->proposeCounter(null, 'chat-a');
        $b = $this->proposeCounter(null, 'chat-a');
        $c = $this->proposeCounter(null, 'chat-b');

        self::assertSame($a->id, $b->id);
        self::assertNotSame($a->id, $c->id);
        self::assertCount(2, $this->mgr()->pending($this->ctx()));
        self::assertCount(2, $this->events(WriteProposed::class));
    }

    public function test_the_per_chat_and_per_user_caps_refuse_without_evicting(): void
    {
        config()->set('ai-assistant.confirmations.max_per_chat', 2);
        config()->set('ai-assistant.confirmations.max_pending_per_user', 3);

        $first = $this->mgr()->propose('shop_write_update', ['order' => 1], $this->ctx(), 'c1');
        $this->mgr()->propose('shop_write_update', ['order' => 2], $this->ctx(), 'c1');
        self::assertSame('too_many_pending', $this->refusal(fn () => $this->mgr()->propose('shop_write_update', ['order' => 3], $this->ctx(), 'c1'))->status);

        $this->mgr()->propose('shop_write_update', ['order' => 3], $this->ctx(), 'c2');
        self::assertSame('too_many_pending', $e = $this->refusal(fn () => $this->mgr()->propose('shop_write_update', ['order' => 4], $this->ctx(), 'c3'))->status);
        self::assertSame(429, (new ConfirmationRefused($e))->httpStatus());

        // Nothing was evicted, another user is not affected.
        self::assertCount(3, $this->mgr()->pending($this->ctx()));
        self::assertSame($first->id, $this->mgr()->pending($this->ctx())[0]->id);
        self::assertNotNull($this->mgr()->propose('counter_increment', [], $this->ctx($this->bob), 'c1'));
    }

    public function test_a_cancelled_proposal_frees_its_slot(): void
    {
        config()->set('ai-assistant.confirmations.max_per_chat', 1);
        $a = $this->proposeCounter(null, 'c1');
        $this->mgr()->cancel($a->id, $this->ctx());

        self::assertNotSame($a->id, $this->proposeCounter(null, 'c1')->id);
    }

    // ---------------------------------------------------------------- confirm

    public function test_confirm_runs_the_host_route_exactly_once_and_a_retry_replays(): void
    {
        $c = $this->proposeCounter();
        $before = $this->total();

        $outcome = $this->mgr()->confirm($c->id, $this->ctx());

        self::assertSame($before + 1, $this->total());
        self::assertSame('executed', $outcome->result->status);
        self::assertTrue($outcome->result->ok);
        self::assertSame(['total' => $before + 1], $outcome->result->data);
        self::assertSame('yes', $outcome->performed);
        self::assertFalse($outcome->replayed);
        self::assertSame(PendingConfirmation::COMPLETED, $outcome->confirmation->state);

        $again = $this->mgr()->confirm($c->id, $this->ctx());

        self::assertSame($before + 1, $this->total(), 'a retry never dispatches again');
        self::assertTrue($again->replayed);
        self::assertSame('executed', $again->result->status);
        self::assertSame(['total' => $before + 1], $again->result->data);
        self::assertSame('yes', $again->performed);
        self::assertCount(1, $this->events(WriteConfirmed::class));
        self::assertCount(1, $this->events(WriteExecuted::class));
        self::assertSame('yes', $this->events(WriteExecuted::class)[0]->record['performed']);
        self::assertSame([], $this->mgr()->pending($this->ctx()), 'a completed confirmation is no longer pending');
    }

    public function test_the_payload_and_the_idempotency_key_reach_the_host_as_proposed(): void
    {
        $c = $this->mgr()->propose('shop_write_create', ['total' => '7.5'], $this->ctx());
        $count = Order::query()->count();

        $outcome = $this->mgr()->confirm($c->id, $this->ctx());

        self::assertSame('executed', $outcome->result->status);
        self::assertSame(201, $outcome->result->httpStatus);
        self::assertSame($count + 1, Order::query()->count());
        $created = Order::query()->orderByDesc('id')->first();
        self::assertSame($this->alice->id, (int) $created->user_id);
        self::assertEquals(7.5, $created->total);
    }

    public function test_a_lock_held_by_someone_else_refuses_with_in_progress_and_nothing_runs(): void
    {
        $c = $this->proposeCounter();
        $before = $this->total();
        $lock = $this->store()->lock($c->id);
        self::assertTrue($lock->get());

        $e = $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()));
        self::assertSame('in_progress', $e->status);
        self::assertSame(409, $e->httpStatus());
        self::assertSame($before, $this->total());

        // A stranger never even sees the lock.
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx($this->bob)))->status);

        $lock->release();
        $this->mgr()->confirm($c->id, $this->ctx());
        $this->mgr()->confirm($c->id, $this->ctx());
        self::assertSame($before + 1, $this->total());
    }

    public function test_an_in_flight_claim_is_never_re_run_and_becomes_outcome_unknown(): void
    {
        $c = $this->proposeCounter();
        $before = $this->total();
        $claimed = $c->with(['state' => PendingConfirmation::IN_FLIGHT, 'claimedAt' => Carbon::now()->getTimestamp()]);
        self::assertTrue($this->store()->write($claimed, 600));

        self::assertSame('in_progress', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);

        Carbon::setTestNow(Carbon::now()->addSeconds(121));
        $e = $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()));
        self::assertSame('outcome_unknown', $e->status);
        self::assertSame(409, $e->httpStatus());
        self::assertSame($before, $this->total());
        self::assertSame('outcome_unknown', $this->events(WriteRefused::class)[1]->record['reason']);

        // Cancelling something in flight is refused too.
        self::assertSame('in_progress', $this->refusal(fn () => $this->mgr()->cancel($c->id, $this->ctx()))->status);
    }

    public function test_a_confirmation_is_bound_to_user_guard_tenant_and_origin(): void
    {
        $c = $this->proposeCounter($this->ctx(null, 'web', [], 'tenant-a'));
        $before = $this->total();

        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx($this->bob, 'web', [], 'tenant-a')))->status);
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx(null, 'admin', [], 'tenant-a')))->status);
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx(null, 'web', [], 'tenant-b')))->status);
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status, 'no tenant is another tenant');
        config()->set('app.url', 'http://other.test');
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx(null, 'web', [], 'tenant-a')))->status, 'another origin');
        config()->set('app.url', 'http://localhost');

        self::assertSame($before, $this->total());
        $reasons = array_map(static fn ($e) => $e->record['reason'], $this->events(WriteRefused::class));
        self::assertSame(['wrong_owner', 'wrong_owner', 'wrong_owner', 'wrong_owner', 'wrong_owner'], $reasons);
        // Untouched: still pending, still confirmable by its owner.
        self::assertSame(PendingConfirmation::PENDING, $this->store()->read($c->id)->state);
        self::assertSame('executed', $this->mgr()->confirm($c->id, $this->ctx(null, 'web', [], 'tenant-a'))->result->status);
        self::assertSame($before + 1, $this->total());
    }

    public function test_find_and_pending_are_scoped_to_the_owner(): void
    {
        $c = $this->proposeCounter();

        self::assertSame($c->id, $this->mgr()->find($c->id, $this->ctx())->id);
        self::assertNull($this->mgr()->find($c->id, $this->ctx($this->bob)));
        self::assertNull($this->mgr()->find(str_repeat('0', 32), $this->ctx()));
        self::assertNull($this->mgr()->find('not-an-id', $this->ctx()));
        self::assertSame([], $this->mgr()->pending($this->ctx($this->bob)));
        self::assertSame([$c->id], array_map(static fn ($p) => $p->id, $this->mgr()->pending($this->ctx())));
    }

    public function test_an_expired_proposal_reports_expired_once_then_not_found_after_retention(): void
    {
        $c = $this->proposeCounter();
        $before = $this->total();

        Carbon::setTestNow(Carbon::now()->addSeconds(601));
        self::assertSame([], $this->mgr()->pending($this->ctx()));
        $e = $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()));
        self::assertSame('expired', $e->status);
        self::assertSame(410, $e->httpStatus());
        self::assertSame('expired', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);
        self::assertSame('expired', $this->mgr()->find($c->id, $this->ctx())->state);
        self::assertCount(1, $this->events(WriteExpired::class), 'audited once');
        self::assertSame($before, $this->total());

        Carbon::setTestNow(Carbon::now()->addSeconds(86400 + 1));
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);
    }

    public function test_find_marks_a_due_proposal_expired_lazily(): void
    {
        $c = $this->proposeCounter();
        Carbon::setTestNow(Carbon::now()->addSeconds(700));

        self::assertSame('expired', $this->mgr()->find($c->id, $this->ctx())->state);
        self::assertSame('expired', $this->mgr()->find($c->id, $this->ctx())->state);
        self::assertCount(1, $this->events(WriteExpired::class));
    }

    public function test_cancel_is_idempotent_and_blocks_confirm_but_not_after_dispatch(): void
    {
        $c = $this->proposeCounter();
        $before = $this->total();

        self::assertSame('cancelled', $this->mgr()->cancel($c->id, $this->ctx())->state);
        self::assertSame('cancelled', $this->mgr()->cancel($c->id, $this->ctx())->state);
        self::assertCount(1, $this->events(WriteCancelled::class));
        self::assertSame('cancelled', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);
        self::assertSame($before, $this->total());

        $d = $this->proposeCounter();
        $this->mgr()->confirm($d->id, $this->ctx());
        $e = $this->refusal(fn () => $this->mgr()->cancel($d->id, $this->ctx()));
        self::assertSame('already_confirmed', $e->status);
        self::assertSame(409, $e->httpStatus());

        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->cancel($d->id, $this->ctx($this->bob)))->status);
    }

    // ------------------------------------------------- tool / switch changes

    public function test_a_tool_changed_between_propose_and_confirm_invalidates_the_confirmation(): void
    {
        $c = $this->proposeCounter();
        $before = $this->total();

        $this->republish(['counter.increment' => 'Reviewed again after the controller changed: still owner scoped.']);

        $e = $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()));
        self::assertSame('context_changed', $e->status);
        self::assertSame(409, $e->httpStatus());
        self::assertSame('invalidated', $this->store()->read($c->id)->state);
        self::assertSame('invalidated', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);
        self::assertSame($before, $this->total());

        // A new proposal is made against the new tool.
        self::assertSame('executed', $this->mgr()->confirm($this->proposeCounter()->id, $this->ctx())->result->status);
    }

    public function test_an_unrelated_republish_leaves_a_pending_confirmation_confirmable(): void
    {
        $c = $this->proposeCounter();

        $this->republish(['shop_write.update' => 'Reviewed again: only the update tool was re-signed.']);

        self::assertSame('executed', $this->mgr()->confirm($c->id, $this->ctx())->result->status);
    }

    public function test_excluding_the_tool_makes_the_confirmation_context_changed(): void
    {
        $c = $this->proposeCounter();
        config()->set('ai-assistant.tools.exclude', ['counter.increment']);

        self::assertSame('context_changed', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);
    }

    public function test_switching_allow_writes_off_refuses_without_consuming_and_back_on_confirms(): void
    {
        $c = $this->proposeCounter();
        $manager = $this->mgr();
        config()->set('ai-assistant.tools.allow_writes', false);

        // Even a manager built before the flip honours it.
        $e = $this->refusal(fn () => $manager->confirm($c->id, $this->ctx()));
        self::assertSame('writes_disabled', $e->status);
        self::assertSame(503, $e->httpStatus());
        self::assertSame('writes_disabled', $this->refusal(fn () => $this->mgr()->propose('counter_increment', [], $this->ctx()))->status);
        self::assertSame([], array_map(static fn ($t) => $t->name, array_filter(AiAssistant::tools($this->ctx()), static fn ($t) => $t->isWrite())));
        self::assertSame(PendingConfirmation::PENDING, $this->store()->read($c->id)->state);

        config()->set('ai-assistant.tools.allow_writes', true);
        self::assertSame('executed', $this->mgr()->confirm($c->id, $this->ctx())->result->status);
    }

    public function test_an_unusable_store_hides_writes_and_refuses_everything(): void
    {
        $c = $this->proposeCounter();

        config()->set('ai-assistant.confirmations.store', 'nothing');
        self::assertSame('store_unavailable', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);
        self::assertSame('store_unavailable', $this->refusal(fn () => $this->mgr()->propose('counter_increment', [], $this->ctx()))->status);
        self::assertSame([], array_filter(AiAssistant::tools($this->ctx()), static fn ($t) => $t->isWrite()));

        config()->set('ai-assistant.confirmations.store', null);
        // The array store is only accepted under the testing environment.
        $this->app['env'] = 'production';
        self::assertSame('store_unavailable', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);
        self::assertSame([], array_filter(AiAssistant::tools($this->ctx()), static fn ($t) => $t->isWrite()));

        $this->app['env'] = 'testing';
        self::assertSame('executed', $this->mgr()->confirm($c->id, $this->ctx())->result->status);
    }

    // ---------------------------------------------------------- host outcomes

    public function test_a_host_422_is_an_outcome_with_errors_and_performed_no(): void
    {
        $c = $this->mgr()->propose('shop_write_add_note', ['order' => $this->aliceOrder->id, 'note' => 'invalid'], $this->ctx());

        $outcome = $this->mgr()->confirm($c->id, $this->ctx());

        self::assertSame('validation_error', $outcome->result->status);
        self::assertFalse($outcome->result->ok);
        self::assertSame(422, $outcome->result->httpStatus);
        self::assertSame('no', $outcome->performed);
        self::assertSame(['note' => ['The note is invalid.']], $outcome->result->errors);
        self::assertSame(PendingConfirmation::COMPLETED, $outcome->confirmation->state);
        self::assertSame('alice-secret', Order::query()->find($this->aliceOrder->id)->secret);

        // Consumed: a retry replays the 422, it never re-runs.
        $again = $this->mgr()->confirm($c->id, $this->ctx());
        self::assertTrue($again->replayed);
        self::assertSame('validation_error', $again->result->status);
        self::assertSame(['note' => ['The note is invalid.']], $again->result->errors);
    }

    public function test_the_hosts_policy_runs_again_at_confirm_time(): void
    {
        // Alice proposes to update Bob's order: the sub-request runs ShopOrderPolicy::update as Alice.
        $c = $this->mgr()->propose('shop_write_update', ['order' => $this->bobOrder->id, 'status' => 'mine now'], $this->ctx());

        $outcome = $this->mgr()->confirm($c->id, $this->ctx());

        self::assertSame('forbidden', $outcome->result->status);
        self::assertSame('no', $outcome->performed);
        self::assertSame('open', Order::query()->find($this->bobOrder->id)->status);
    }

    public function test_a_redirect_is_performed_unknown(): void
    {
        $c = $this->mgr()->propose('shop_write_archive', ['order' => $this->aliceOrder->id], $this->ctx());

        $outcome = $this->mgr()->confirm($c->id, $this->ctx());

        self::assertSame('redirect', $outcome->result->status);
        self::assertSame('unknown', $outcome->performed);
        self::assertSame('archived', Order::query()->find($this->aliceOrder->id)->status);
    }

    public function test_a_5xx_is_performed_unknown_and_never_retried(): void
    {
        $c = $this->mgr()->propose('shop_write_boom', ['order' => $this->aliceOrder->id], $this->ctx());

        $outcome = $this->mgr()->confirm($c->id, $this->ctx());

        self::assertSame('server_error', $outcome->result->status);
        self::assertSame(500, $outcome->result->httpStatus);
        self::assertSame('unknown', $outcome->performed);
        self::assertSame('boom', Order::query()->find($this->aliceOrder->id)->status);
        self::assertStringNotContainsString('boom"', json_encode($outcome->result->toArray()) ?: '', 'the 5xx body is never forwarded');

        Order::query()->whereKey($this->aliceOrder->id)->update(['status' => 'open']);
        self::assertTrue($this->mgr()->confirm($c->id, $this->ctx())->replayed);
        self::assertSame('open', Order::query()->find($this->aliceOrder->id)->status, 'not re-run');
    }

    // ----------------------------------------------------------------- safety

    public function test_a_tampered_or_junk_record_is_not_found_and_audited(): void
    {
        $c = $this->mgr()->propose('shop_write_update', ['order' => $this->aliceOrder->id, 'status' => 'fine'], $this->ctx());
        $key = $this->store()->key($c->id);
        $record = json_decode((string) Cache::get($key), true);
        $record['payload']['status'] = 'edited';
        Cache::put($key, json_encode($record), 600);

        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);
        self::assertSame('tampered', $this->events(WriteRefused::class)[0]->record['reason']);

        Cache::put($key, 'junk', 600);
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);
        self::assertNull($this->mgr()->find($c->id, $this->ctx()));
        self::assertSame('open', Order::query()->find($this->aliceOrder->id)->status);
    }

    public function test_confirm_is_refused_inside_a_tool_call(): void
    {
        $c = $this->proposeCounter();
        $seen = [];
        $this->addRoute('__t/inside', function () use ($c, &$seen) {
            try {
                $this->mgr()->confirm($c->id, $this->ctx());
                $seen[] = 'confirmed';
            } catch (ConfirmationRefused $e) {
                $seen[] = $e->status;
            }

            return response()->json(['ok' => true]);
        });
        $this->addTools($this->handTool('t_inside', '__t/inside'));

        self::assertTrue($this->execute('t_inside', [], $this->ctx())->ok);

        self::assertSame(['recursive'], $seen);
        self::assertSame('recursive', $this->events(WriteRefused::class)[0]->record['reason']);
        self::assertSame(PendingConfirmation::PENDING, $this->store()->read($c->id)->state);
    }

    public function test_execute_on_a_write_tool_is_confirmation_required_and_dispatches_nothing(): void
    {
        $before = $this->total();

        $result = AiAssistant::execute('counter_increment', [], $this->ctx());

        self::assertFalse($result->ok);
        self::assertSame('confirmation_required', $result->status);
        self::assertSame($before, $this->total());
    }

    public function test_audit_lines_carry_names_and_a_keyed_digest_but_never_values(): void
    {
        config()->set('ai-assistant.audit.enabled', true);
        $secret = 'SECRET-NOTE-9d1f';
        $c = $this->mgr()->propose('shop_write_update', ['order' => $this->aliceOrder->id, 'status' => $secret], $this->ctx(), 'chat9');
        $this->mgr()->confirm($c->id, $this->ctx());
        $other = $this->mgr()->propose('shop_write_update', ['order' => $this->aliceOrder->id, 'status' => $secret.'2'], $this->ctx());
        $this->mgr()->cancel($other->id, $this->ctx());
        try {
            $this->mgr()->confirm($other->id, $this->ctx($this->bob));
        } catch (ConfirmationRefused) {
        }

        $log = $this->auditLog();
        foreach (['write_proposed', 'write_confirmed', 'write_executed', 'write_cancelled', 'write_refused'] as $line) {
            self::assertStringContainsString('ai_assistant.'.$line, $log);
        }
        self::assertStringNotContainsString($secret, $log);
        self::assertStringContainsString('"fields":["status"]', $log);
        self::assertStringContainsString('"uri":"shop/orders/{order}"', $log);

        $record = $this->events(WriteProposed::class)[0]->record;
        self::assertSame($c->id, $record['confirmation_id']);
        self::assertSame('chat9', $record['chat_id']);
        self::assertSame(['status'], $record['fields']);
        self::assertFalse($record['tests_signed_off']);
        self::assertSame(hash_hmac('sha256', $c->canonicalPayload(), hash_hmac('sha256', 'laravel-ai-assistant/confirmations/audit/v1', (string) ToolManifest::configuredKey(), true)), $record['payload_hmac']);
        self::assertStringNotContainsString($secret, json_encode($record) ?: '');
        // The events carry a payload-free view.
        $view = $this->events(WriteProposed::class)[0]->confirmation;
        self::assertSame($c->id, $view->id);
        self::assertSame(['status'], $view->fieldNames);
        self::assertSame($c->payloadSha256(), $view->payloadSha256);
        self::assertCount(1, $this->events(WriteExecuted::class));
    }

    public function test_nothing_under_confirmation_has_static_state_and_the_manager_is_not_shared(): void
    {
        foreach (glob(dirname(__DIR__, 3).'/src/Confirmation/*.php') ?: [] as $file) {
            $class = 'MohamedFayez\\AiAssistant\\Confirmation\\'.basename($file, '.php');
            self::assertSame([], (new \ReflectionClass($class))->getStaticProperties(), $class);
        }

        self::assertNotSame(AiAssistant::confirmations(), AiAssistant::confirmations());
    }

    public function test_an_unresolvable_tenant_refuses_the_proposal(): void
    {
        $this->app->bind(TenantResolver::class, static fn () => new class implements TenantResolver
        {
            public function resolve(AuthContext $ctx): ?string
            {
                throw new \RuntimeException('no tenant');
            }
        });

        self::assertSame('tenant_unresolved', $this->refusal(fn () => $this->proposeCounter())->status);
    }
}
