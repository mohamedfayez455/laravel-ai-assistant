<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Confirmation;

use Carbon\Carbon;
use Fixtures\GatewayShop\Models\Order;
use Illuminate\Support\Facades\Cache;
use MohamedFayez\AiAssistant\AiAssistantServiceProvider;
use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Audit\Events\WriteCancelled;
use MohamedFayez\AiAssistant\Audit\Events\WriteConfirmed;
use MohamedFayez\AiAssistant\Audit\Events\WriteExecuted;
use MohamedFayez\AiAssistant\Audit\Events\WriteExpired;
use MohamedFayez\AiAssistant\Audit\Events\WriteProposed;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationSigner;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationView;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Confirmation\PendingConfirmation;
use MohamedFayez\AiAssistant\Execution\ArgumentValidator;
use MohamedFayez\AiAssistant\Execution\ClaimedWrite;
use MohamedFayez\AiAssistant\Execution\ExecutionGateway;
use MohamedFayez\AiAssistant\Execution\ExecutionScope;
use MohamedFayez\AiAssistant\Execution\HttpDispatchStrategy;
use MohamedFayez\AiAssistant\Execution\Redactor;
use MohamedFayez\AiAssistant\Execution\RequestScope;
use MohamedFayez\AiAssistant\Execution\ResponseInterpreter;
use MohamedFayez\AiAssistant\Execution\SubRequestFactory;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Tests\ConfirmationTestCase;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * Regression tests of the P5 security review (ADR 0013, threat model): encrypted records without values once settled,
 * payload-free events, the unforgeable dispatch capability, the kill switch before the claim, proposal flooding,
 * the CSRF acknowledgement, and the sign-off / evidence-age rules of the review commands.
 */
final class SecurityHardeningTest extends ConfirmationTestCase
{
    private const SECRET = 'SECRET-NOTE-7f3a';

    private function raw(string $id)
    {
        return Cache::get($this->store()->key($id));
    }

    /**
     * @return array<string, mixed>
     */
    private function decrypted(string $id): array
    {
        $plain = (new ConfirmationSigner(ToolManifest::configuredKey()))->decrypt((string) $this->raw($id), $id);
        self::assertNotNull($plain);

        return json_decode($plain, true);
    }

    private function proposeSecret(?string $chat = null): PendingConfirmation
    {
        return $this->mgr()->propose('shop_write_create', ['total' => 12.5, 'note' => self::SECRET], $this->ctx(), $chat);
    }

    // ------------------------------------------------------------ MEDIUM 1

    public function test_a_pending_record_is_encrypted_at_rest(): void
    {
        $c = $this->proposeSecret();

        $raw = $this->raw($c->id);
        self::assertIsString($raw);
        self::assertStringNotContainsString(self::SECRET, $raw);
        self::assertStringNotContainsString(self::SECRET, (string) base64_decode(substr($raw, 3)));
        self::assertStringNotContainsString('shop_write_create', $raw);
        self::assertSame(self::SECRET, $this->decrypted($c->id)['payload']['note'], 'it is there while pending, only encrypted');
        self::assertSame(self::SECRET, $this->mgr()->find($c->id, $this->ctx())->payload['note']);
    }

    public function test_cancelled_and_expired_records_keep_no_values(): void
    {
        $cancelled = $this->proposeSecret('c1');
        $this->mgr()->cancel($cancelled->id, $this->ctx());

        $expiring = $this->mgr()->propose('shop_write_create', ['total' => 13, 'note' => self::SECRET], $this->ctx(), 'c2');
        Carbon::setTestNow(Carbon::now()->addSeconds(601));
        self::assertSame('expired', $this->mgr()->find($expiring->id, $this->ctx())->state);

        foreach ([$cancelled->id => 'cancelled', $expiring->id => 'expired'] as $id => $state) {
            $record = $this->decrypted($id);
            self::assertSame($state, $record['state']);
            self::assertSame([], $record['payload'], $state);
            self::assertStringNotContainsString(self::SECRET, (string) json_encode($record), $state);
            self::assertSame(['total', 'note'], array_column($record['fields'], 'name'));
            self::assertSame([null, null], array_column($record['fields'], 'value'));
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $record['payload_sha256']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $record['payload_hmac']);
            self::assertNotSame('', $record['title']);
            self::assertNotSame('', $record['summary']);

            $read = $this->mgr()->find($id, $this->ctx());
            self::assertSame([], $read->payload);
            self::assertSame([], (array) $read->toPublicArray()['payload'], 'a settled confirmation shows no values either');
            self::assertSame([null, null], array_column($read->toPublicArray()['fields'], 'value'));
        }
    }

    public function test_a_completed_record_keeps_no_payload_values_but_replays_the_capped_result(): void
    {
        $c = $this->proposeSecret();
        $outcome = $this->mgr()->confirm($c->id, $this->ctx());

        $record = $this->decrypted($c->id);
        self::assertSame('completed', $record['state']);
        self::assertSame([], $record['payload']);
        self::assertSame([null, null], array_column($record['fields'], 'value'));
        self::assertSame($c->payloadSha256(), $record['payload_sha256']);
        self::assertSame('yes', $record['performed']);
        self::assertNotNull($record['result']);

        $replay = $this->mgr()->confirm($c->id, $this->ctx());
        self::assertTrue($replay->replayed);
        self::assertSame($outcome->result->status, $replay->result->status);
        self::assertSame('yes', $replay->performed);
        self::assertSame([], $replay->confirmation->payload);
        self::assertSame(1, Order::query()->where('note', self::SECRET)->count(), 'dispatched once');
    }

    public function test_an_in_flight_record_keeps_no_values_either(): void
    {
        $c = $this->proposeSecret();
        $this->store()->write($c->with(['state' => 'in_flight', 'claimedAt' => time()]), 100);

        $record = $this->decrypted($c->id);
        self::assertSame([], $record['payload']);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($record));
    }

    public function test_events_carry_a_payload_free_view(): void
    {
        $c = $this->proposeSecret('c1');
        $this->mgr()->confirm($c->id, $this->ctx());
        $other = $this->mgr()->propose('shop_write_create', ['total' => 14, 'note' => self::SECRET], $this->ctx(), 'c2');
        $this->mgr()->cancel($other->id, $this->ctx());
        $late = $this->mgr()->propose('shop_write_create', ['total' => 15, 'note' => self::SECRET], $this->ctx(), 'c3');
        Carbon::setTestNow(Carbon::now()->addSeconds(601));
        $this->mgr()->find($late->id, $this->ctx());

        foreach ([WriteProposed::class, WriteConfirmed::class, WriteExecuted::class, WriteCancelled::class, WriteExpired::class] as $class) {
            self::assertNotEmpty($this->events($class), $class);

            foreach ($this->events($class) as $event) {
                self::assertInstanceOf(ConfirmationView::class, $event->confirmation, $class);
                self::assertFalse(property_exists($event->confirmation, 'payload'), $class);
                self::assertFalse(property_exists($event->confirmation, 'fields'), $class);
                self::assertStringNotContainsString(self::SECRET, (string) json_encode([$event->record, $event->confirmation, $event->confirmation->toArray()]), $class);
            }
        }

        $view = $this->events(WriteProposed::class)[0]->confirmation;
        self::assertSame(['total', 'note'], $view->fieldNames);
        self::assertSame($c->payloadSha256(), $view->payloadSha256);
        self::assertSame((string) $this->alice->id, $view->userId);
        self::assertStringNotContainsString(self::SECRET, $this->auditLog());
    }

    public function test_tampered_ciphertext_and_a_rotated_app_key_read_as_not_found(): void
    {
        $c = $this->proposeSecret();
        $good = (string) $this->raw($c->id);
        $bytes = (string) base64_decode(substr($good, 3));
        $flipped = 'e1.'.base64_encode(substr($bytes, 0, 40).chr(ord($bytes[40]) ^ 1).substr($bytes, 41));

        Cache::put($this->store()->key($c->id), $flipped, 100);
        self::assertNull($this->mgr()->find($c->id, $this->ctx()));
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->cancel($c->id, $this->ctx()))->status);

        Cache::put($this->store()->key($c->id), $good, 100);
        self::assertNotNull($this->mgr()->find($c->id, $this->ctx()));

        config()->set('app.key', 'base64:'.base64_encode(str_repeat('z', 32)));
        self::assertNull($this->mgr()->find($c->id, $this->ctx()), 'a rotated key cannot read it');
        self::assertSame('not_found', $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()))->status);
        self::assertSame(0, Order::query()->where('note', self::SECRET)->count());
    }

    public function test_the_encryption_is_a_precondition_of_a_usable_store(): void
    {
        self::assertTrue((new ConfirmationSigner('base64:'.base64_encode(str_repeat('k', 32))))->canEncrypt());
        self::assertNull((new ConfirmationSigner(''))->encrypt('x', 'id'), 'no key, no encryption');
        self::assertNull((new ConfirmationSigner(null))->decrypt('e1.AAAA', 'id'));
    }

    // ------------------------------------------------------------ MEDIUM 2

    private function directGateway(string $secret = 'known-secret', bool $writes = true, bool $enabled = true): array
    {
        $scope = $this->app->make(ExecutionScope::class);
        $strategy = new HttpDispatchStrategy(
            $this->app, new SubRequestFactory, new RequestScope($this->app), $scope,
            new ResponseInterpreter($this->app->make(Redactor::class), 32768), $secret, static fn (): bool => $writes,
        );
        $gateway = new ExecutionGateway($this->app->make(ToolRegistry::class), new ArgumentValidator, [$strategy], $scope, $this->app->make(AuditLogger::class), $enabled, $secret, static fn (): bool => $writes);

        return [$gateway, $strategy];
    }

    public function test_a_claim_issued_with_the_right_secret_dispatches(): void
    {
        [$gateway] = $this->directGateway();
        $before = $this->total();
        $tool = $this->app->make(ToolRegistry::class)->find('counter_increment');

        $result = $gateway->executeWrite(ClaimedWrite::issue('known-secret', $tool, [], str_repeat('a', 32)), $this->ctx());

        self::assertTrue($result->ok);
        self::assertSame($before + 1, $this->total());
    }

    public function test_the_gateway_and_the_strategy_refuse_a_call_without_a_valid_claim(): void
    {
        [$gateway, $strategy] = $this->directGateway();
        $before = $this->total();
        $tool = $this->app->make(ToolRegistry::class)->find('counter_increment');

        $forged = (new \ReflectionClass(ClaimedWrite::class))->newInstanceWithoutConstructor();
        $wrongSecret = ClaimedWrite::issue('another-secret', $tool, [], str_repeat('a', 32));
        // The provider's real secret is not reachable: a claim made with a guess does not verify.
        $guessed = ClaimedWrite::issue('', $tool, [], str_repeat('a', 32));

        foreach (['forged' => $forged, 'wrong secret' => $wrongSecret, 'empty secret' => $guessed] as $label => $claim) {
            foreach ([$gateway->executeWrite($claim, $this->ctx()), $strategy->executeWrite($claim, $this->ctx())] as $result) {
                self::assertFalse($result->ok, $label);
                self::assertSame('confirmation_required', $result->status, $label);
                self::assertSame('no', $result->meta['performed'], $label);
            }
        }

        // The application's own gateway, whose secret only the manager has.
        $own = $this->app->make(ExecutionGateway::class)->executeWrite($wrongSecret, $this->ctx());
        self::assertSame('confirmation_required', $own->status);
        self::assertSame($before, $this->total(), 'nothing ran');
    }

    public function test_a_claim_cannot_be_reused_for_another_payload_or_confirmation(): void
    {
        $tool = $this->app->make(ToolRegistry::class)->find('shop_write_update');
        $claim = ClaimedWrite::issue('known-secret', $tool, ['order' => 1, 'status' => 'shipped'], str_repeat('a', 32));

        self::assertTrue($claim->verifiedBy('known-secret'));
        self::assertFalse($claim->verifiedBy('other'));
        self::assertFalse($claim->verifiedBy(''));
        self::assertSame(['order' => 1, 'status' => 'shipped'], $claim->payload());
        self::assertSame(str_repeat('a', 32), $claim->confirmationId());
        self::assertTrue((new \ReflectionMethod(ClaimedWrite::class, '__construct'))->isPrivate());
    }

    public function test_a_non_write_tool_is_refused_even_with_a_valid_claim(): void
    {
        [$gateway, $strategy] = $this->directGateway();
        $registry = $this->app->make(ToolRegistry::class);
        $read = null;
        foreach ($registry->manifest()->tools as $tool) {
            if (! $tool->isWrite()) {
                $read = $tool;
                break;
            }
        }
        self::assertNotNull($read);

        $claim = ClaimedWrite::issue('known-secret', $read, [], str_repeat('b', 32));

        foreach ([$gateway->executeWrite($claim, $this->ctx()), $strategy->executeWrite($claim, $this->ctx())] as $result) {
            self::assertSame('confirmation_required', $result->status);
            self::assertSame('no', $result->meta['performed']);
        }
    }

    public function test_writes_off_refuses_the_dispatch_at_the_gateway_and_the_strategy(): void
    {
        [$gateway, $strategy] = $this->directGateway('known-secret', false);
        $before = $this->total();
        $claim = ClaimedWrite::issue('known-secret', $this->app->make(ToolRegistry::class)->find('counter_increment'), [], str_repeat('c', 32));

        foreach ([$gateway->executeWrite($claim, $this->ctx()), $strategy->executeWrite($claim, $this->ctx())] as $result) {
            self::assertSame('disabled', $result->status);
            self::assertSame('no', $result->meta['performed']);
        }

        self::assertSame($before, $this->total());
    }

    // -------------------------------------------------------------- LOW 1

    public function test_execution_disabled_refuses_before_the_claim_and_leaves_the_confirmation_pending(): void
    {
        $c = $this->proposeCounter();
        $before = $this->total();
        config()->set('ai-assistant.execution.enabled', false);

        $e = $this->refusal(fn () => $this->mgr()->confirm($c->id, $this->ctx()));
        self::assertSame('execution_disabled', $e->status);
        self::assertSame(503, $e->httpStatus());
        $this->confirmHttp($c->id)->assertStatus(503)->assertJson(['status' => 'execution_disabled']);

        self::assertSame('pending', $this->mgr()->find($c->id, $this->ctx())->state, 'not consumed');
        self::assertSame($before, $this->total());

        config()->set('ai-assistant.execution.enabled', true);
        $this->confirmHttp($c->id)->assertOk()->assertJson(['performed' => 'yes']);
        self::assertSame($before + 1, $this->total());
    }

    // -------------------------------------------------------------- LOW 2

    public function test_the_default_per_chat_cap_is_two(): void
    {
        self::assertSame(2, config('ai-assistant.confirmations.max_per_chat'));

        $this->mgr()->propose('shop_write_update', ['order' => 1], $this->ctx(), 'c1');
        $this->mgr()->propose('shop_write_update', ['order' => 2], $this->ctx(), 'c1');

        self::assertSame('too_many_pending', $this->refusal(fn () => $this->mgr()->propose('shop_write_update', ['order' => 3], $this->ctx(), 'c1'))->status);
    }

    public function test_identical_proposals_without_a_chat_id_return_the_pending_one(): void
    {
        $a = $this->proposeSecret();
        $b = $this->proposeSecret();
        $differs = $this->mgr()->propose('shop_write_create', ['total' => 99, 'note' => self::SECRET], $this->ctx());
        $other = $this->mgr()->propose('shop_write_create', ['total' => 12.5, 'note' => self::SECRET], $this->ctx($this->bob));

        self::assertSame($a->id, $b->id);
        self::assertNotSame($a->id, $differs->id);
        self::assertNotSame($a->id, $other->id, 'another user is never deduplicated');
        self::assertCount(2, $this->mgr()->pending($this->ctx()));
        self::assertCount(3, $this->events(WriteProposed::class));
    }

    public function test_the_model_is_told_how_many_changes_already_wait(): void
    {
        $this->mgr()->propose('shop_write_update', ['order' => 1], $this->ctx(), 'other-chat');
        $this->model([
            LlmResponse::toolUse([['id' => 'a', 'name' => 'counter_increment', 'input' => []]]),
            LlmResponse::text('Asked.'),
        ]);

        $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'go']]])->assertOk();

        $block = end($this->llm->requests[1]->messages)->content[0];
        $content = json_decode($block['content'], true);
        self::assertSame('pending_confirmation', $content['status']);
        self::assertSame(2, $content['pending_count']);
    }

    // -------------------------------------------------------------- LOW 3

    public function test_a_console_proposal_binds_to_the_app_url_origin_and_confirms_in_the_same_context(): void
    {
        // The test runs in the console with no matched route: the origin is app.url, and the HTTP confirm
        // (a real request on that host) matches it.
        $c = $this->proposeCounter();
        self::assertSame('http://localhost', $c->origin);
        $this->confirmHttp($c->id)->assertOk();

        $d = $this->proposeCounter(null, 'x');
        $this->confirmHttp($d->id, null, [], ['X-Requested-With' => 'XMLHttpRequest'], '', 'http://evil.test')->assertStatus(404);
        $this->actingAs($this->alice)->getJson('http://localhost/ai-assistant/confirmations/'.$d->id)->assertOk()->assertJson(['confirmation' => ['state' => 'pending']]);

        // The origin code has no silent catch around a container method that may not exist.
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/src/Confirmation/ConfirmationManager.php');
        self::assertStringNotContainsString('Container::getInstance()->runningInConsole', $source);
        self::assertStringContainsString("method_exists(\$app, 'runningInConsole')", $source);
    }

    // -------------------------------------------------------------- LOW 4

    public function test_the_header_stays_required_unless_the_csrf_risk_is_acknowledged(): void
    {
        $id = $this->proposeCounter()->id;
        $before = $this->total();

        config()->set('ai-assistant.confirmations.require_ajax_header', false);
        $this->confirmHttp($id, null, [], [])->assertStatus(400)->assertJson(['status' => 'header_required']);
        $this->confirmHttp($id, null, [], [], '/cancel')->assertStatus(400);
        self::assertSame($before, $this->total());

        config()->set('ai-assistant.confirmations.i_understand_csrf_risk', true);
        $this->confirmHttp($id, null, [], [])->assertOk();
        self::assertSame($before + 1, $this->total());

        // The acknowledgement alone does not switch the header off.
        config()->set('ai-assistant.confirmations.require_ajax_header', true);
        $second = $this->mgr()->propose('shop_write_update', ['order' => $this->aliceOrder->id, 'status' => 'shipped'], $this->ctx())->id;
        $this->confirmHttp($second, null, [], [])->assertStatus(400);
    }

    public function test_disabling_the_header_check_logs_a_warning_at_boot(): void
    {
        $log = $this->dir.'/boot.log';
        config()->set('logging.default', 'bootlog');
        config()->set('logging.channels.bootlog', ['driver' => 'single', 'path' => $log, 'level' => 'debug']);
        config()->set('ai-assistant.confirmations.require_ajax_header', false);

        (new AiAssistantServiceProvider($this->app))->boot();

        self::assertStringContainsString('ignored without confirmations.i_understand_csrf_risk', (string) file_get_contents($log));

        config()->set('ai-assistant.confirmations.i_understand_csrf_risk', true);
        (new AiAssistantServiceProvider($this->app))->boot();
        self::assertStringContainsString('the X-Requested-With check is OFF', (string) file_get_contents($log));
    }

    // ------------------------------------------------------------- FIXTURE

    public function test_a_note_sent_through_a_confirmed_write_is_persisted(): void
    {
        $c = $this->proposeSecret();
        $outcome = $this->mgr()->confirm($c->id, $this->ctx());

        self::assertTrue($outcome->result->ok, (string) json_encode($outcome->result->toArray()));
        self::assertSame('yes', $outcome->performed);
        self::assertSame(self::SECRET, Order::query()->where('user_id', $this->alice->id)->orderByDesc('id')->first()->note);
    }

    private function refusal(callable $action): ConfirmationRefused
    {
        try {
            $action();
        } catch (ConfirmationRefused $e) {
            return $e;
        }

        self::fail('Expected a ConfirmationRefused.');
    }
}
