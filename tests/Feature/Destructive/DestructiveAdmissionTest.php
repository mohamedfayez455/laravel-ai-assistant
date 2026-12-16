<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Destructive;

use Fixtures\GatewayShop\Models\Address;
use Fixtures\GatewayShop\Models\Shredder;
use Illuminate\Support\Facades\Gate;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Confirmation\PendingConfirmation;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\PasswordConfirmationResolver;
use MohamedFayez\AiAssistant\Tests\DestructiveRuntimeTestCase;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * ADR 0015 §2.D and §4: who is offered, may propose and may confirm a deletion: the switches, the host's Gate ability
 * (defined, allowed, Gate::before included), the stateless-user rule, the probe and the proposal caps.
 */
final class DestructiveAdmissionTest extends DestructiveRuntimeTestCase
{
    private function registry(): ToolRegistry
    {
        return $this->app->make(ToolRegistry::class);
    }

    /**
     * @return list<string>
     */
    private function slugsFor(?AuthContext $ctx = null): array
    {
        return array_map(static fn ($t): string => $t->slug, $this->registry()->forContext($ctx ?? $this->ctx()));
    }

    // ------------------------------------------------------------ visibility

    public function test_every_runtime_condition_is_needed_to_offer_a_destructive_tool(): void
    {
        self::assertContains(self::ADDRESS, $this->slugsFor());
        self::assertNotNull($this->registry()->find($this->toolName()));

        foreach ([
            'tools.allow_destructive' => false,
            'tools.allow_writes' => false,
            'audit.enabled' => false,
        ] as $key => $value) {
            config()->set('ai-assistant.'.$key, $value);
            self::assertNotContains(self::ADDRESS, $this->slugsFor(), $key);
            self::assertNull($this->registry()->find($this->toolName()), $key);
            config()->set('ai-assistant.'.$key, ! $value);
        }

        self::assertContains(self::ADDRESS, $this->slugsFor());
    }

    public function test_a_user_the_ability_denies_is_never_offered_the_tool(): void
    {
        self::assertNotContains(self::ADDRESS, $this->slugsFor($this->ctx($this->bob)));
        // It is still "visible" (the registry), only not offered: propose says why.
        $this->expectExceptionObject(new ConfirmationRefused('destructive_forbidden'));
        $this->proposeDelete($this->bobAddress, null, $this->bob);
    }

    public function test_revoking_the_ability_hides_the_tool_at_once(): void
    {
        self::assertContains(self::ADDRESS, $this->slugsFor());

        $this->adminAllowed = false;

        self::assertNotContains(self::ADDRESS, $this->slugsFor());
    }

    public function test_the_ability_name_is_configurable(): void
    {
        config()->set('ai-assistant.destructive.ability', 'archive-records');

        // The new name is not defined: nobody.
        self::assertNotContains(self::ADDRESS, $this->slugsFor());

        Gate::define('archive-records', static fn ($user): bool => true);
        self::assertContains(self::ADDRESS, $this->slugsFor($this->ctx($this->bob)));
    }

    public function test_an_undefined_ability_admits_nobody_even_with_a_gate_before_hook(): void
    {
        // A fresh application without the ability, and a super-admin hook that would grant everything.
        $this->app->make(\Illuminate\Contracts\Auth\Access\Gate::class)->before(static fn () => true);
        config()->set('ai-assistant.destructive.ability', 'never.defined');

        self::assertNotContains(self::ADDRESS, $this->slugsFor());

        try {
            $this->proposeDelete();
            self::fail('an undefined ability must refuse');
        } catch (ConfirmationRefused $e) {
            self::assertSame('destructive_forbidden', $e->status);
        }
    }

    public function test_a_gate_before_hook_counts_once_the_ability_is_defined(): void
    {
        $this->adminAllowed = false;
        self::assertNotContains(self::ADDRESS, $this->slugsFor());

        $this->app->make(\Illuminate\Contracts\Auth\Access\Gate::class)->before(static fn () => true);

        self::assertContains(self::ADDRESS, $this->slugsFor());
    }

    public function test_the_ability_callback_receives_the_intent(): void
    {
        $seen = [];
        Gate::define('ai-assistant.destructive', function ($user, $intent = null) use (&$seen): bool {
            $seen[] = $intent;

            return true;
        });

        $c = $this->proposeDelete();

        $intent = end($seen);
        self::assertSame($this->toolName(), $intent->tool);
        self::assertSame(self::ADDRESS, $intent->slug);
        self::assertSame(Address::class, $intent->model);
        self::assertSame('address', $intent->param);
        self::assertSame((string) $this->aliceAddress->id, $intent->key);
        self::assertSame($c->target['key'], $intent->key);

        try {
            $intent->key = '1';
            self::fail('read-only');
        } catch (\LogicException) {
            self::assertSame((string) $this->aliceAddress->id, $intent->key);
        }
    }

    // ------------------------------------------------------------- confirm

    public function test_the_ability_revoked_between_propose_and_confirm_is_a_403_and_the_record_stays_pending(): void
    {
        $c = $this->proposeDelete();
        $this->adminAllowed = false;

        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertStatus(403)->assertJsonPath('status', 'destructive_forbidden');

        self::assertSame(PendingConfirmation::PENDING, $this->store()->read($c->id)->state);
        self::assertNull(Address::find($this->aliceAddress->id)->deleted_at);
        self::assertContains('ability_denied', array_column($this->auditLines('write_refused'), 'reason'));

        // Restored: confirmable again.
        $this->adminAllowed = true;
        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertOk();
    }

    public function test_an_undefined_ability_at_confirm_is_a_403_even_with_a_gate_before_hook(): void
    {
        $c = $this->proposeDelete();
        config()->set('ai-assistant.destructive.ability', 'removed.ability');
        $this->app->make(\Illuminate\Contracts\Auth\Access\Gate::class)->before(static fn () => true);

        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertStatus(403)->assertJsonPath('status', 'destructive_forbidden');
        self::assertContains('ability_undefined', array_column($this->auditLines('write_refused'), 'reason'));
        self::assertSame(PendingConfirmation::PENDING, $this->store()->read($c->id)->state);
    }

    public function test_the_admin_gate_is_checked_before_the_password(): void
    {
        $c = $this->proposeDelete();
        $this->adminAllowed = false;

        // No password either: the answer is the 403, not the 423.
        $this->confirmHttp($c->id)->assertStatus(403);
    }

    // ------------------------------------------------------ stateless users

    private function signApi(): string
    {
        $this->signed[] = 'api_shop_address.delete';
        $this->publishSignedOff(...$this->signed);

        return $this->toolName('api_shop_address.delete');
    }

    public function test_a_token_user_without_a_session_cannot_confirm_a_deletion(): void
    {
        $tool = $this->signApi();
        $ctx = $this->ctx($this->alice, 'token', ['Authorization' => 'Bearer token-alice']);

        $c = $this->mgr()->propose($tool, ['address' => $this->aliceAddress->id], $ctx);

        try {
            $this->mgr()->confirm($c->id, $ctx);
            self::fail('no session, no password confirmation');
        } catch (ConfirmationRefused $e) {
            self::assertSame('password_confirmation_unavailable', $e->status);
            self::assertSame(403, $e->httpStatus());
        }

        self::assertSame(PendingConfirmation::PENDING, $this->store()->read($c->id)->state);
        self::assertNull(Address::find($this->aliceAddress->id)->deleted_at);
        self::assertContains('password_confirmation_unavailable', array_column($this->auditLines('write_refused'), 'reason'));
    }

    public function test_a_host_resolver_lets_a_token_user_confirm(): void
    {
        $tool = $this->signApi();
        $ctx = $this->ctx($this->alice, 'token', ['Authorization' => 'Bearer token-alice']);
        $calls = new \stdClass;
        $calls->n = 0;
        $this->app->bind(PasswordConfirmationResolver::class, fn () => new class($calls) implements PasswordConfirmationResolver
        {
            public function __construct(private \stdClass $calls) {}

            public function supports(AuthContext $ctx): bool
            {
                return true;
            }

            public function confirmedAt(AuthContext $ctx): ?int
            {
                $this->calls->n++;

                return time() - 10;
            }
        });

        $c = $this->mgr()->propose($tool, ['address' => $this->aliceAddress->id], $ctx);
        $outcome = $this->mgr()->confirm($c->id, $ctx);

        self::assertSame('yes', $outcome->performed);
        self::assertGreaterThan(0, $calls->n);
        self::assertNotNull(Address::withTrashed()->find($this->aliceAddress->id)->deleted_at);
        self::assertNull(Address::find($this->aliceAddress->id));
    }

    public function test_a_resolver_that_never_confirms_gives_a_423_and_one_that_throws_is_not_a_confirmation(): void
    {
        $this->app->bind(PasswordConfirmationResolver::class, fn () => new class implements PasswordConfirmationResolver
        {
            public function supports(AuthContext $ctx): bool
            {
                return true;
            }

            public function confirmedAt(AuthContext $ctx): ?int
            {
                throw new \RuntimeException('boom');
            }
        });

        $c = $this->proposeDelete();

        try {
            $this->mgr()->confirm($c->id, $this->ctx());
            self::fail('must be refused');
        } catch (ConfirmationRefused $e) {
            self::assertSame('password_confirmation_required', $e->status);
            self::assertSame($c->id, $e->details['confirmation_id']);
        }
    }

    // ---------------------------------------------------------------- probe

    public function test_a_model_that_fails_the_probe_hides_the_tool_and_invalidates_pending_confirmations(): void
    {
        $c = $this->proposeDelete();

        // The same tool, now bound to a model that hard-deletes at runtime (a swapped class).
        $path = (string) config('ai-assistant.tools.manifest_path');
        $manifest = ToolManifest::load($path, ToolManifest::configuredKey());
        $tools = [];
        foreach ($manifest->tools as $tool) {
            if ($tool->slug === self::ADDRESS) {
                $tool = clone $tool;
                $tool->binding['soft_delete']['model'] = Shredder::class;
                $tool->review['destructive_signoff']['model'] = Shredder::class;
            }
            $tools[] = $tool;
        }
        file_put_contents($path, ToolManifest::create($manifest->generatedAt, $manifest->packageVersion, $manifest->report, $tools, [], ToolManifest::configuredKey())->toJson());

        self::assertNotContains(self::ADDRESS, $this->slugsFor());

        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertStatus(409)->assertJsonPath('status', 'context_changed');
        self::assertSame(PendingConfirmation::INVALIDATED, $this->store()->read($c->id)->state);
        self::assertContains('soft_delete_probe_failed', array_column($this->auditLines('write_refused'), 'reason'));
        self::assertNull(Address::find($this->aliceAddress->id)->deleted_at);
    }

    // ----------------------------------------------------------------- caps

    public function test_three_pending_deletions_per_user(): void
    {
        $made = [];
        for ($i = 0; $i < 3; $i++) {
            $made[] = $this->proposeDelete(Address::create(['user_id' => $this->alice->id, 'line1' => 'a'.$i]));
        }

        try {
            $this->proposeDelete(Address::create(['user_id' => $this->alice->id, 'line1' => 'a4']));
            self::fail('the fourth pending deletion must be refused');
        } catch (ConfirmationRefused $e) {
            self::assertSame('too_many_pending', $e->status);
        }

        // The same deletion again is the same confirmation, not a new one.
        self::assertSame($made[0]->id, $this->proposeDelete(Address::find($made[0]->target['key']))->id);
    }

    public function test_one_deletion_per_chat_and_the_same_deletion_across_chats_is_deduplicated(): void
    {
        $second = Address::create(['user_id' => $this->alice->id, 'line1' => 'second']);

        $first = $this->proposeDelete(null, 'chat-a');

        try {
            $this->proposeDelete($second, 'chat-a');
            self::fail('one destructive proposal per chat');
        } catch (ConfirmationRefused $e) {
            self::assertSame('too_many_pending', $e->status);
        }

        // Another chat: allowed for a different record; the same record is the same confirmation, always.
        self::assertNotSame($first->id, $this->proposeDelete($second, 'chat-b')->id);
        self::assertSame($first->id, $this->proposeDelete(null, 'chat-c')->id);
    }

    public function test_a_model_that_asks_for_two_deletions_in_one_chat_gets_one_proposal(): void
    {
        $second = Address::create(['user_id' => $this->alice->id, 'line1' => 'second']);

        $body = $this->chat('delete my addresses', [
            [$this->toolName(), ['address' => $this->aliceAddress->id]],
            [$this->toolName(), ['address' => $second->id]],
        ]);

        self::assertCount(1, $body['pending_confirmations']);
        self::assertSame('too_many_pending', json_decode($this->llm->requests[1]->messages[2]->content[1]['content'], true)['status']);
    }

    public function test_a_proposal_for_a_record_the_user_does_not_own_is_refused_by_the_host_at_confirm(): void
    {
        // The package binds the id, the host policy still decides: Alice is an admin, not Bob's owner.
        $c = $this->proposeDelete($this->bobAddress);

        $response = $this->confirmHttp($c->id, null, $this->passwordConfirmedNow());
        $response->assertOk();
        self::assertSame('forbidden', $response->json('result.status'));
        self::assertSame('no', $response->json('performed'));
        self::assertNull(Address::find($this->bobAddress->id)->deleted_at);
    }
}
