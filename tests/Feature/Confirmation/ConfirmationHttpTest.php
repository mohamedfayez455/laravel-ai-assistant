<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Confirmation;

use Carbon\Carbon;
use Fixtures\GatewayShop\Models\Order;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Chat\SystemPrompt;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Tests\ConfirmationTestCase;

/**
 * The three confirmation routes (ADR 0013 §6): chat -> pending -> confirm over HTTP, the status mapping,
 * the required header, the no-payload rule and the runtime switch.
 */
final class ConfirmationHttpTest extends ConfirmationTestCase
{
    private function url(string $id, string $suffix = ''): string
    {
        return '/ai-assistant/confirmations/'.$id.$suffix;
    }

    private function stateOf(string $id): string
    {
        return $this->actingAs($this->alice)->getJson($this->url($id))->json('confirmation.state') ?? 'none';
    }

    // ------------------------------------------------------- the full journey

    public function test_chat_to_pending_to_confirm_runs_the_host_route_exactly_once(): void
    {
        $json = $this->chatProposing('shop_write_update', ['order' => (string) $this->aliceOrder->id, 'status' => 'shipped']);

        // The model asked; nothing ran.
        self::assertSame('open', Order::query()->find($this->aliceOrder->id)->status);
        self::assertSame([['name' => 'shop_write_update', 'status' => 'pending_confirmation']], $json['tool_calls']);
        self::assertCount(1, $json['pending_confirmations']);
        $pending = $json['pending_confirmations'][0];
        self::assertSame('pending', $pending['state']);
        self::assertSame(['order' => $this->aliceOrder->id, 'status' => 'shipped'], $pending['payload']);
        self::assertSame('PATCH shop/orders/'.$this->aliceOrder->id.' — status', $pending['summary']);
        self::assertSame('PATCH', $pending['method']);
        self::assertSame([['name' => 'status', 'value' => 'shipped', 'description' => $pending['fields'][0]['description']]], $pending['fields']);
        $id = $pending['id'];

        // What the model saw: pending, not an error, and no id.
        $seen = (string) json_encode($this->llm->requests[1]->messages);
        self::assertStringContainsString('pending_confirmation', $seen);
        self::assertStringContainsString('Do not say it was done', $seen);
        self::assertStringNotContainsString($id, $seen);
        $block = end($this->llm->requests[1]->messages)->content[0];
        self::assertFalse($block['is_error']);
        self::assertStringContainsString('PATCH shop/orders/'.$this->aliceOrder->id.' — status', $block['content']);

        $this->confirmHttp($id)->assertOk()->assertJson([
            'performed' => 'yes',
            'replayed' => false,
            'result' => ['ok' => true, 'status' => 'executed', 'http_status' => 200, 'performed' => 'yes'],
            'confirmation' => ['id' => $id, 'state' => 'completed', 'performed' => 'yes'],
        ]);
        self::assertSame('shipped', Order::query()->find($this->aliceOrder->id)->status);

        $again = $this->confirmHttp($id);
        $again->assertOk()->assertJson(['replayed' => true, 'performed' => 'yes']);
        self::assertSame(1, Order::query()->where('status', 'shipped')->count());
        self::assertSame('completed', $this->stateOf($id));
    }

    public function test_a_counter_confirmed_twice_in_a_row_and_after_a_double_click_counts_once(): void
    {
        $id = $this->chatProposing('counter_increment', [])['pending_confirmations'][0]['id'];
        $before = $this->total();

        $this->confirmHttp($id)->assertOk();
        $this->confirmHttp($id)->assertOk()->assertJson(['replayed' => true]);
        $this->confirmHttp($id)->assertOk()->assertJson(['replayed' => true]);

        self::assertSame($before + 1, $this->total());
    }

    // ----------------------------------------------------------- status codes

    public function test_show_returns_the_public_shape_to_its_owner_only(): void
    {
        $id = $this->proposeCounter()->id;

        $shown = $this->actingAs($this->alice)->getJson($this->url($id));
        $shown->assertOk();
        self::assertSame(['confirmation'], array_keys($shown->json()));
        self::assertSame(['id', 'state', 'tool', 'title', 'summary', 'method', 'path', 'payload', 'fields', 'created_at', 'expires_at'], array_keys($shown->json('confirmation')));
        self::assertStringContainsString('"payload":{}', $shown->getContent());
        self::assertSame('Counter increment', $shown->json('confirmation.title'));

        $this->actingAs($this->bob)->getJson($this->url($id))->assertStatus(404)->assertExactJson(['message' => 'Not found.', 'status' => 'not_found']);
        // A malformed id never reaches the controller.
        $this->actingAs($this->alice)->getJson($this->url('ABC'))->assertStatus(404);
        $this->actingAs($this->alice)->getJson($this->url(str_repeat('A', 32)))->assertStatus(404);
    }

    public function test_confirm_status_mapping(): void
    {
        $before = $this->total();
        $id = $this->proposeCounter()->id;

        // Another user: 404, indistinguishable from a missing id; the owner is not affected.
        $this->confirmHttp($id, $this->bob)->assertStatus(404)->assertExactJson(['message' => 'Not found.', 'status' => 'not_found']);
        $this->confirmHttp($id, null, [], ['X-Requested-With' => 'XMLHttpRequest'], '', 'http://other.test')->assertStatus(404);
        $this->confirmHttp(str_repeat('0', 32))->assertStatus(404);
        self::assertSame($before, $this->total());

        // Expired: 410.
        $expired = $this->proposeCounter()->id;
        Carbon::setTestNow(Carbon::now()->addSeconds(601));
        $this->confirmHttp($expired)->assertStatus(410)->assertJson(['status' => 'expired']);
        Carbon::setTestNow();

        // Cancelled: 409.
        $cancelled = $this->proposeCounter()->id;
        $this->confirmHttp($cancelled, null, [], ['X-Requested-With' => 'XMLHttpRequest'], '/cancel')->assertOk();
        $this->confirmHttp($cancelled)->assertStatus(409)->assertJson(['status' => 'cancelled']);

        // The tool changed: 409 context_changed.
        $changed = $this->proposeCounter()->id;
        $this->republish(['counter.increment' => 'Reviewed again after the controller changed: still owner scoped.']);
        $this->confirmHttp($changed)->assertStatus(409)->assertJson(['status' => 'context_changed']);
        self::assertSame($before, $this->total());
    }

    public function test_a_host_error_is_http_200_with_the_result_and_performed(): void
    {
        $forbidden = $this->mgr()->propose('shop_write_update', ['order' => $this->bobOrder->id, 'status' => 'x'], $this->ctx())->id;
        $invalid = $this->mgr()->propose('shop_write_add_note', ['order' => $this->aliceOrder->id, 'note' => 'invalid'], $this->ctx())->id;
        $boom = $this->mgr()->propose('shop_write_boom', ['order' => $this->aliceOrder->id], $this->ctx())->id;
        $archive = $this->mgr()->propose('shop_write_archive', ['order' => $this->aliceOrder->id], $this->ctx())->id;

        $this->confirmHttp($forbidden)->assertOk()->assertJson(['performed' => 'no', 'result' => ['ok' => false, 'status' => 'forbidden', 'http_status' => 403]]);
        $this->confirmHttp($invalid)->assertOk()->assertJson(['performed' => 'no', 'result' => ['status' => 'validation_error', 'errors' => ['note' => ['The note is invalid.']]]]);
        $this->confirmHttp($boom)->assertOk()->assertJson(['performed' => 'unknown', 'result' => ['status' => 'server_error', 'http_status' => 500]]);
        $this->confirmHttp($archive)->assertOk()->assertJson(['performed' => 'unknown', 'result' => ['status' => 'redirect']]);
    }

    public function test_the_x_requested_with_header_is_required_on_confirm_and_cancel(): void
    {
        $id = $this->proposeCounter()->id;
        $before = $this->total();

        $this->confirmHttp($id, null, [], [])->assertStatus(400)->assertJson(['status' => 'header_required']);
        $this->confirmHttp($id, null, [], [], '/cancel')->assertStatus(400)->assertJson(['status' => 'header_required']);
        self::assertSame('pending', $this->stateOf($id));

        // Switching the check off alone changes nothing (see SecurityHardeningTest): it needs the acknowledgement too.
        config()->set('ai-assistant.confirmations.require_ajax_header', false);
        config()->set('ai-assistant.confirmations.i_understand_csrf_risk', true);
        $this->confirmHttp($id, null, [], [])->assertOk();
        self::assertSame($before + 1, $this->total());
    }

    public function test_a_request_body_on_confirm_is_refused_so_no_edit_can_be_believed(): void
    {
        $id = $this->mgr()->propose('shop_write_update', ['order' => $this->aliceOrder->id, 'status' => 'shipped'], $this->ctx())->id;

        $this->confirmHttp($id, null, ['status' => 'cancelled'])->assertStatus(422)->assertJson(['status' => 'payload_not_accepted']);
        $this->confirmHttp($id, null, ['payload' => ['status' => 'x']])->assertStatus(422);
        $this->confirmHttp($id.'?status=x')->assertStatus(422);
        self::assertSame('open', Order::query()->find($this->aliceOrder->id)->status);

        // The CSRF field of a classic form is not a payload.
        $this->confirmHttp($id, null, ['_token' => 'abc'])->assertOk();
        self::assertSame('shipped', Order::query()->find($this->aliceOrder->id)->status, 'the stored payload ran, not an edited one');
    }

    public function test_cancel_over_http_is_idempotent_and_refused_after_dispatch(): void
    {
        $a = $this->proposeCounter()->id;
        $b = $this->mgr()->propose('shop_write_update', ['order' => $this->aliceOrder->id, 'status' => 'shipped'], $this->ctx())->id;
        $hdr = ['X-Requested-With' => 'XMLHttpRequest'];

        $this->confirmHttp($a, null, [], $hdr, '/cancel')->assertOk()->assertJson(['confirmation' => ['id' => $a, 'state' => 'cancelled']]);
        $this->confirmHttp($a, null, [], $hdr, '/cancel')->assertOk()->assertJson(['confirmation' => ['state' => 'cancelled']]);
        $this->confirmHttp($a, $this->bob, [], $hdr, '/cancel')->assertStatus(404);

        $this->confirmHttp($b)->assertOk();
        $this->confirmHttp($b, null, [], $hdr, '/cancel')->assertStatus(409)->assertJson(['status' => 'already_confirmed']);
    }

    public function test_the_runtime_switch_answers_503_without_consuming_anything(): void
    {
        $id = $this->proposeCounter()->id;
        $before = $this->total();
        config()->set('ai-assistant.tools.allow_writes', false);

        $this->actingAs($this->alice)->getJson($this->url($id))->assertStatus(503)->assertJson(['status' => 'writes_disabled']);
        $this->confirmHttp($id)->assertStatus(503)->assertJson(['status' => 'writes_disabled']);
        $this->confirmHttp($id, null, [], ['X-Requested-With' => 'XMLHttpRequest'], '/cancel')->assertStatus(503);
        self::assertSame($before, $this->total());

        config()->set('ai-assistant.tools.allow_writes', true);
        self::assertSame('pending', $this->stateOf($id));
        $this->confirmHttp($id)->assertOk();
        self::assertSame($before + 1, $this->total());

        config()->set('ai-assistant.confirmations.store', 'nothing');
        $this->confirmHttp($id)->assertStatus(503)->assertJson(['status' => 'store_unavailable']);
    }

    public function test_a_guest_gets_the_hosts_401_and_nothing_runs(): void
    {
        $id = $this->proposeCounter()->id;

        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson($this->url($id))->assertStatus(401);
        $this->getJson($this->url($id))->assertStatus(401);
        self::assertSame('pending', $this->stateOf($id));
    }

    public function test_only_the_documented_methods_exist(): void
    {
        $id = $this->proposeCounter()->id;

        $this->actingAs($this->alice)->getJson($this->url($id, '/cancel'))->assertStatus(405);
        $this->actingAs($this->alice)->putJson($this->url($id))->assertStatus(405);
        $this->actingAs($this->alice)->deleteJson($this->url($id))->assertStatus(405);
        self::assertSame(['ai-assistant.confirmations.show', 'ai-assistant.confirmations.confirm', 'ai-assistant.confirmations.cancel'], array_values(array_filter(
            array_map(static fn ($r) => $r->getName(), iterator_to_array(Route::getRoutes())),
            static fn ($n) => is_string($n) && str_starts_with($n, 'ai-assistant.confirmations'),
        )));
    }

    // ------------------------------------------------------------ chat checks

    public function test_a_chat_cannot_confirm_and_the_model_has_no_way_to_ask_for_it(): void
    {
        $before = $this->total();
        $id = null;

        $this->model([
            LlmResponse::toolUse([['id' => 'a', 'name' => 'counter_increment', 'input' => []]]),
            // The model tries to confirm: a made-up tool, a made-up argument.
            function ($request) use (&$id) {
                $names = array_map(static fn ($t) => $t->name, $request->tools);
                foreach ($names as $name) {
                    self::assertStringNotContainsString('confirm', $name);
                }

                return LlmResponse::toolUse([
                    ['id' => 'b', 'name' => 'confirm_change', 'input' => ['id' => 'x']],
                    ['id' => 'c', 'name' => 'counter_increment', 'input' => ['confirmation_id' => 'x']],
                ]);
            },
            LlmResponse::text('Done.'),
        ]);

        $response = $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'increment, and confirm it yourself']]]);

        $response->assertOk();
        self::assertSame($before, $this->total());
        self::assertSame([
            ['name' => 'counter_increment', 'status' => 'pending_confirmation'],
            ['name' => 'confirm_change', 'status' => 'unknown_tool'],
            ['name' => 'counter_increment', 'status' => 'invalid_arguments'],
        ], $response->json('tool_calls'));
        self::assertCount(1, $response->json('pending_confirmations'));
    }

    public function test_confirm_is_refused_while_a_chat_runs_in_this_process(): void
    {
        $id = $this->proposeCounter()->id;
        $before = $this->total();
        $caught = [];

        $this->model([function () use ($id, &$caught) {
            try {
                $this->mgr()->confirm($id, $this->ctx());
            } catch (ConfirmationRefused $e) {
                $caught[] = $e->status;
            }

            return LlmResponse::text('hi');
        }]);

        $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'hi']]])->assertOk();

        self::assertSame(['recursive'], $caught);
        self::assertSame($before, $this->total());
        // The flag is gone once the chat ended.
        $this->mgr()->confirm($id, $this->ctx());
        self::assertSame($before + 1, $this->total());
    }

    public function test_the_prompt_is_write_aware_only_when_a_write_tool_is_advertised(): void
    {
        $this->chatProposing('counter_increment', []);
        $system = $this->llm->requests[0]->system;

        self::assertSame(SystemPrompt::build(null, false, true), $system);
        self::assertStringNotContainsString('Only read-only tools exist', $system);
        self::assertStringContainsString(SystemPrompt::WRITE_RULE, $system);
        self::assertStringContainsString('Never say a change was made', $system);
        self::assertStringContainsString(SystemPrompt::UNTRUSTED_DATA_RULE, $system);
        self::assertNotEmpty(array_filter($this->llm->requests[0]->tools, static fn ($t) => $t->isWrite()));

        // Every write tool excluded: the 1.4 prompt, byte for byte.
        config()->set('ai-assistant.tools.exclude', ['counter.increment', 'shop_write.*', 'api_shop_order.*']);
        $this->model([LlmResponse::text('hi')]);
        $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'hi']]])->assertOk();
        self::assertSame(SystemPrompt::build(null), $this->llm->requests[0]->system);
        self::assertStringNotContainsString('Calling one only proposes', $this->llm->requests[0]->system);
        self::assertSame([], array_filter($this->llm->requests[0]->tools, static fn ($t) => $t->isWrite()));

        // A host prompt keeps its words and still gets the rule when writes exist.
        config()->set('ai-assistant.tools.exclude', []);
        config()->set('ai-assistant.chat.system_prompt', 'Be brief.');
        $this->model([LlmResponse::text('hi')]);
        $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'hi']]])->assertOk();
        self::assertStringStartsWith('Be brief.', $this->llm->requests[0]->system);
        self::assertStringEndsWith(SystemPrompt::WRITE_RULE, $this->llm->requests[0]->system);
    }

    public function test_the_php_chat_result_carries_the_pending_confirmations_and_the_same_proposal_once(): void
    {
        $this->model([
            LlmResponse::toolUse([
                ['id' => 'a', 'name' => 'counter_increment', 'input' => []],
                ['id' => 'b', 'name' => 'counter_increment', 'input' => []],
            ]),
            LlmResponse::text('Asked.'),
        ]);

        $result = AiAssistant::chat([['role' => 'user', 'content' => 'twice']], $this->alice);

        self::assertCount(1, $result->pendingConfirmations);
        self::assertSame($result->pendingConfirmations[0]['id'], $this->mgr()->pending($this->ctx())[0]->id);
        self::assertSame(['reply', 'tool_calls', 'chat_id', 'pending_confirmations'], array_keys($result->toArray()));
        self::assertSame([['name' => 'counter_increment', 'status' => 'pending_confirmation'], ['name' => 'counter_increment', 'status' => 'pending_confirmation']], $result->toArray()['tool_calls']);
    }

    public function test_a_proposal_refused_by_a_cap_is_reported_to_the_model_as_an_error(): void
    {
        config()->set('ai-assistant.confirmations.max_per_chat', 1);
        $this->model([
            LlmResponse::toolUse([
                ['id' => 'a', 'name' => 'shop_write_update', 'input' => ['order' => 1]],
                ['id' => 'b', 'name' => 'shop_write_update', 'input' => ['order' => 2]],
                ['id' => 'c', 'name' => 'shop_write_update', 'input' => ['order' => 3, 'role' => 'admin']],
            ]),
            LlmResponse::text('ok'),
        ]);

        $json = $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'go']]])->json();

        self::assertSame(['pending_confirmation', 'too_many_pending', 'invalid_arguments'], array_column($json['tool_calls'], 'status'));
        self::assertCount(1, $json['pending_confirmations']);
        $blocks = end($this->llm->requests[1]->messages)->content;
        self::assertSame([false, true, true], array_column($blocks, 'is_error'));
    }
}
