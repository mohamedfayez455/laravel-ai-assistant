<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Guardrails;

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use MohamedFayez\AiAssistant\Audit\Events\ChatCompleted;
use MohamedFayez\AiAssistant\Chat\Orchestrator;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Guardrails\GuardrailConfig;
use MohamedFayez\AiAssistant\Guardrails\Guardrails;
use MohamedFayez\AiAssistant\Llm\LlmException;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Tests\GuardrailsTestCase;
use MohamedFayez\AiAssistant\Tests\Support\FakeCacheFactory;
use MohamedFayez\AiAssistant\Tests\Support\FlakyStore;

/**
 * The guardrail plane around the chat loop (ADR 0014 sections 4 to 7), end to end on GatewayShop with a scripted model.
 */
final class GuardrailsChatTest extends GuardrailsTestCase
{
    /** @var \ArrayObject<int, int> */
    private \ArrayObject $hits;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hits = new \ArrayObject;
        $hits = $this->hits;
        $this->addRoute('__t/count', static function () use ($hits) {
            $hits[] = 1;

            return response()->json(['ok' => true]);
        });
        $this->addTools($this->handTool('count_hits', '__t/count'));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{id: string, name: string, input: array<string, mixed>}
     */
    private function use(string $id, string $name, array $input = []): array
    {
        return ['id' => $id, 'name' => $name, 'input' => $input];
    }

    // ---- budgets -------------------------------------------------------------------------------------------------

    public function test_a_chat_is_charged_its_counted_usage_and_records_it(): void
    {
        $this->model([
            LlmResponse::toolUse([$this->use('a', 'count_hits')], null, ['input_tokens' => 1000, 'output_tokens' => 100]),
            LlmResponse::text('ok', ['input_tokens' => 1200, 'output_tokens' => 50, 'cache_read_input_tokens' => 10]),
        ]);

        $result = $this->chat();

        self::assertSame('end_turn', $result->stopReason);
        self::assertNull($result->guardrail);
        self::assertSame(1000 + 100 + 1200 + 50 + 10, $this->usedBy());

        self::assertCount(1, $this->usages);
        $usage = $this->usages[0];
        self::assertSame($result->chatId, $usage['chat_id']);
        self::assertSame(2, $usage['calls']);
        self::assertSame(['input' => 2200, 'output' => 150, 'cache_creation' => 0, 'cache_read' => 10], $usage['tokens']);
        self::assertSame(2360, $usage['counted']);
        self::assertNull($usage['estimated_cost']);
        self::assertSame('2026-05-10', $usage['day']);
        self::assertSame('UTC', $usage['timezone']);
        self::assertTrue($usage['metered']);
        self::assertSame(['user' => ['used' => 2360, 'limit' => 200000]], $usage['scopes']);
        self::assertNull($usage['tenant']);
        self::assertFalse($usage['ranked']);
        self::assertStringNotContainsString('What is my order', (string) json_encode($usage));
        self::assertSame([], $this->trips);
    }

    public function test_a_response_without_usage_is_charged_its_whole_reservation(): void
    {
        $this->model([LlmResponse::text('ok')]);

        $this->chat();

        self::assertSame($this->firstReserve(), $this->usedBy());
    }

    public function test_the_estimated_cost_appears_only_with_pricing(): void
    {
        $this->limits(['budgets.pricing' => ['currency' => 'SAR', 'input' => 3, 'output' => 15]]);
        $this->model([LlmResponse::text('ok', ['input_tokens' => 1000000, 'output_tokens' => 1000000])]);
        $this->limits(['budgets.per_user_daily' => 0, 'budgets.global_daily' => 0]);

        $this->chat();

        self::assertSame(18.0, $this->usages[0]['estimated_cost']);
        self::assertSame('SAR', $this->usages[0]['currency']);
    }

    public function test_a_provider_error_releases_the_reservation_exactly(): void
    {
        $this->burn(300);
        $this->model([static function (): LlmResponse {
            throw new LlmException('provider down');
        }]);

        try {
            $this->chat();
            self::fail('the provider error must propagate');
        } catch (LlmException) {
            self::addToAssertionCount(1);
        }

        self::assertSame(301 - 1, $this->usedBy());
        self::assertSame([], $this->usages, 'no model call completed');
    }

    public function test_an_exhausted_user_is_refused_before_the_provider_is_called(): void
    {
        $reserve = $this->firstReserve();
        $this->limits(['budgets.per_user_daily' => $reserve + 500]);
        $this->model([LlmResponse::text('one', ['input_tokens' => 1000, 'output_tokens' => 200])]);

        self::assertSame('one', $this->chat()->reply);
        self::assertSame(1200, $this->usedBy());

        // The fake has no turn left: it would throw if the provider were called.
        $second = $this->chat();

        self::assertSame('budget_exceeded', $second->stopReason);
        self::assertSame(Orchestrator::BUDGET_REPLY, $second->reply);
        self::assertSame(['status' => 'budget_exceeded', 'scope' => 'user', 'retry_after' => 12 * 3600, 'before_model' => true], $second->guardrail);
        self::assertSame(['status' => 'budget_exceeded', 'scope' => 'user', 'retry_after' => 12 * 3600], $second->toArray()['guardrail']);
        self::assertCount(1, $this->llm->requests);
        self::assertSame(1200, $this->usedBy(), 'a refused reservation leaves the counter alone');
        self::assertSame('user', $this->trips[0]['scope']);
        self::assertSame('budget', $this->trips[0]['guardrail']);
        self::assertSame('budget_exceeded', $this->trips[0]['reason']);
    }

    public function test_an_already_exhausted_scope_is_a_fast_refusal(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000]);
        $this->burn(1000);
        $this->model([]);

        $result = $this->chat();

        self::assertSame('budget_exceeded', $result->stopReason);
        self::assertTrue($result->guardrail['before_model']);
        self::assertCount(0, $this->llm->requests);
    }

    public function test_http_returns_429_with_retry_after_seconds_to_the_next_boundary(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000]);
        $this->burn(1000);
        $this->model([]);
        Carbon::setTestNow(Carbon::parse('2026-05-10 23:00:00', 'UTC'));

        $response = $this->http();

        $response->assertStatus(429);
        $response->assertHeader('Retry-After', '3600');
        self::assertSame(['message', 'status', 'scope', 'retry_after'], array_keys($response->json()));
        self::assertSame('budget_exceeded', $response->json('status'));
        self::assertSame('user', $response->json('scope'));
        self::assertSame(3600, $response->json('retry_after'));
        self::assertSame(Orchestrator::BUDGET_REPLY, $response->json('message'));
    }

    public function test_the_budget_resets_at_the_next_boundary(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000]);
        $this->burn(1000);
        $this->model([LlmResponse::text('fresh day')]);

        self::assertSame('budget_exceeded', $this->chat()->stopReason);

        $this->limits(['budgets.per_user_daily' => 200000]);
        Carbon::setTestNow(Carbon::parse('2026-05-11 00:00:01', 'UTC'));
        self::assertSame('fresh day', $this->chat()->reply);
    }

    public function test_budgets_are_per_user(): void
    {
        $limit = $this->firstReserve() * 2;
        $this->limits(['budgets.per_user_daily' => $limit]);
        $this->burn($limit);
        $this->model([LlmResponse::text('bob is fine')]);

        self::assertSame('budget_exceeded', $this->chat()->stopReason);
        self::assertSame('bob is fine', $this->chat('hi', $this->bob)->reply);
    }

    public function test_mid_chat_exhaustion_runs_no_tool_of_that_response(): void
    {
        $this->limits(['budgets.per_user_daily' => $this->firstReserve() + 300]);
        $this->model([
            LlmResponse::toolUse([$this->use('a', 'count_hits'), $this->use('b', 'order_get', ['order' => $this->aliceOrder->id])], null, ['input_tokens' => 1000, 'output_tokens' => 200]),
        ]);

        $result = $this->chat();

        self::assertCount(0, $this->hits, 'no tool ran');
        self::assertSame('budget_exceeded', $result->stopReason);
        self::assertSame(Orchestrator::BUDGET_REPLY, $result->reply);
        self::assertFalse($result->guardrail['before_model']);
        self::assertSame('user', $result->guardrail['scope']);
        self::assertSame([['name' => 'count_hits', 'status' => 'budget_exceeded'], ['name' => 'order_get', 'status' => 'budget_exceeded']], array_map(static fn ($c) => ['name' => $c['name'], 'status' => $c['status']], $result->toolCalls));
        self::assertCount(1, $this->llm->requests);

        // The transcript stays well formed: every tool_use is answered.
        self::assertSame(['user', 'assistant', 'user'], array_column($result->messages, 'role'));
        $blocks = $this->lastBlocks($result);
        self::assertSame(['a', 'b'], array_column($blocks, 'tool_use_id'));
        foreach ($blocks as $block) {
            self::assertTrue($block['is_error']);
            self::assertSame('budget_exceeded', json_decode($block['content'], true)['status']);
        }
        self::assertSame(1200, $this->usedBy());
    }

    public function test_mid_chat_exhaustion_over_http_is_a_200_with_the_guardrail_key(): void
    {
        $this->limits(['budgets.per_user_daily' => $this->firstReserve() + 300]);
        $this->model([LlmResponse::toolUse([$this->use('a', 'count_hits')], null, ['input_tokens' => 1000, 'output_tokens' => 200])]);

        $response = $this->http();

        $response->assertOk();
        self::assertSame(['reply', 'tool_calls', 'chat_id', 'guardrail'], array_keys($response->json()));
        self::assertSame([['name' => 'count_hits', 'status' => 'budget_exceeded']], $response->json('tool_calls'));
        self::assertSame(['status' => 'budget_exceeded', 'scope' => 'user', 'retry_after' => 12 * 3600], $response->json('guardrail'));
        self::assertCount(0, $this->hits);
    }

    public function test_when_a_parallel_chat_takes_the_rest_the_loop_stops_before_the_call_but_the_tools_ran(): void
    {
        $limit = $this->firstReserve() * 3;
        $this->limits(['budgets.per_user_daily' => $limit]);
        // The tool route plays "another chat of this user": it spends everything that is left.
        $this->addRoute('__t/steal', function () use ($limit) {
            $this->burn($limit);

            return response()->json(['ok' => true]);
        });
        $this->addTools($this->handTool('steal', '__t/steal'));
        $this->model([LlmResponse::toolUse([$this->use('a', 'steal')], null, ['input_tokens' => 10, 'output_tokens' => 10])]);

        $result = $this->chat();

        self::assertSame('budget_exceeded', $result->stopReason);
        self::assertSame('ok', $result->toolCalls[0]['status'], 'the tool had already run');
        self::assertFalse($result->guardrail['before_model']);
        self::assertCount(1, $this->llm->requests);
    }

    public function test_users_only_ever_see_user_or_shared(): void
    {
        $this->limits(['budgets.per_user_daily' => 0, 'budgets.global_daily' => 1000]);
        $this->burn(1000);
        $this->model([]);

        foreach ([$this->alice, $this->bob] as $user) {
            $result = $this->chat('hi', $user);
            self::assertSame('shared', $result->guardrail['scope']);
            self::assertSame('shared', $this->http('hi', $user)->json('scope'));
        }
        self::assertSame('global', $this->trips[0]['scope'], 'the audit records the real scope');
        self::assertStringNotContainsString('1000', Orchestrator::BUDGET_REPLY);
    }

    public function test_tenant_budgets_isolate_tenants_and_the_resolver_error_is_unavailable(): void
    {
        $alice = $this->alice->id;
        $this->app->bind(TenantResolver::class, static fn (): TenantResolver => new class($alice) implements TenantResolver
        {
            public function __construct(private int $aliceId) {}

            public function resolve(AuthContext $ctx): ?string
            {
                return (int) $ctx->user()->getAuthIdentifier() === $this->aliceId ? 'acme' : 'beta';
            }
        });
        $limit = $this->firstReserve() * 2;
        $this->limits(['budgets.per_user_daily' => 0, 'budgets.per_tenant_daily' => $limit]);
        $this->burn($limit, $this->alice);
        $this->model([LlmResponse::text('beta is fine')]);

        $acme = $this->chat('hi', $this->alice);
        self::assertSame('budget_exceeded', $acme->stopReason);
        self::assertSame('shared', $acme->guardrail['scope']);
        self::assertSame('acme', $this->trips[0]['tenant']);

        self::assertSame('beta is fine', $this->chat('hi', $this->bob)->reply);
        self::assertSame('beta', $this->usages[0]['tenant']);
    }

    public function test_an_unresolvable_tenant_refuses_the_chat_with_503_and_nothing_is_sent(): void
    {
        $this->app->bind(TenantResolver::class, static fn (): TenantResolver => new class implements TenantResolver
        {
            public function resolve(AuthContext $ctx): ?string
            {
                throw new \RuntimeException('no tenant');
            }
        });
        $this->limits(['budgets.per_tenant_daily' => 1000]);
        $this->model([]);

        $result = $this->chat();
        self::assertSame('tenant_unresolved', $result->stopReason);
        self::assertSame(Orchestrator::UNAVAILABLE_REPLY, $result->reply);
        self::assertTrue($result->guardrail['before_model']);
        self::assertCount(0, $this->llm->requests);
        self::assertSame('tenant', $this->trips[0]['guardrail']);

        $response = $this->http();
        $response->assertStatus(503);
        self::assertSame(['message' => 'The assistant is unavailable.', 'status' => 'tenant_unresolved'], $response->json());
    }

    public function test_the_tenant_resolver_is_never_called_without_a_tenant_budget(): void
    {
        $calls = new \ArrayObject;
        $this->app->bind(TenantResolver::class, static fn (): TenantResolver => new class($calls) implements TenantResolver
        {
            public function __construct(private \ArrayObject $calls) {}

            public function resolve(AuthContext $ctx): ?string
            {
                $this->calls[] = 1;

                return 'acme';
            }
        });
        $this->model([LlmResponse::text('ok')]);

        $this->chat();

        self::assertCount(0, $calls);
    }

    // ---- store ---------------------------------------------------------------------------------------------------

    /**
     * @return list<array{string, callable}>
     */
    private function badStores(): array
    {
        return [
            ['the null store', function (): void {
                config(['cache.stores.nothing' => ['driver' => 'null'], 'ai-assistant.guardrails.store' => 'nothing']);
            }],
            ['the array store outside testing', function (): void {
                $this->app['env'] = 'production';
            }],
        ];
    }

    public function test_an_unusable_store_fails_closed_with_503_and_nothing_is_sent(): void
    {
        foreach ($this->badStores() as [$label, $break]) {
            $this->trips = [];
            $break();
            $this->model([]);

            $result = $this->chat();
            self::assertSame('guardrails_unavailable', $result->stopReason, $label);
            self::assertSame(Orchestrator::UNAVAILABLE_REPLY, $result->reply);
            self::assertTrue($result->guardrail['before_model']);
            self::assertCount(0, $this->llm->requests);
            self::assertSame(['guardrail' => 'store', 'reason' => 'store_unavailable', 'mode' => 'closed'], array_intersect_key($this->trips[0], array_flip(['guardrail', 'reason', 'mode'])));

            $this->app['env'] = 'testing';
            if ($label === 'the null store') {
                $this->http()->assertStatus(503)->assertJson(['status' => 'guardrails_unavailable']);
            }

            config(['ai-assistant.guardrails.store' => null]);
        }
    }

    public function test_a_closed_store_failure_logs_an_actionable_error_while_the_body_stays_generic(): void
    {
        config(['cache.stores.nothing' => ['driver' => 'null'], 'ai-assistant.guardrails.store' => 'nothing']);
        $this->model([]);
        Log::spy();

        $response = $this->http();

        $response->assertStatus(503);
        self::assertSame(['message' => 'The assistant is unavailable.', 'status' => 'guardrails_unavailable'], $response->json());
        Log::shouldHaveReceived('error')->once()->withArgs(static fn (string $message): bool => str_contains($message, 'null cache store')
            && str_contains($message, 'guardrails.store')
            && str_contains($message, 'CACHE_DRIVER')
            && str_contains($message, 'AI_ASSISTANT_GUARDRAILS=false'));
    }

    public function test_a_user_without_an_auth_identifier_is_refused_closed_with_a_distinct_reason(): void
    {
        Log::spy();
        $seen = 0;
        foreach ([null, [1, 2]] as $id) {
            $this->trips = [];
            $this->model([]);
            // Fail-open must not let such a user into a shared bucket either.
            config(['ai-assistant.guardrails.on_store_failure' => 'open']);

            $result = AiAssistant::chat([['role' => 'user', 'content' => 'hi']], new GenericUser(['id' => $id]));

            self::assertSame('guardrails_unavailable', $result->stopReason);
            self::assertSame(Orchestrator::UNAVAILABLE_REPLY, $result->reply);
            self::assertTrue($result->guardrail['before_model']);
            self::assertCount(0, $this->llm->requests);
            self::assertSame('user_unidentified', $this->trips[0]['reason']);
            $seen++;
            Log::shouldHaveReceived('error')->times($seen)->withArgs(static fn (string $message): bool => str_contains($message, 'getAuthIdentifier') && str_contains($message, 'AI_ASSISTANT_GUARDRAILS=false'));
        }
    }

    public function test_with_the_master_switch_off_nothing_of_the_guardrails_runs(): void
    {
        $spy = new FakeCacheFactory(new FlakyStore);
        $this->app->instance(CacheFactory::class, $spy);
        // Everything that could refuse is on and the store is unusable: none of it may matter.
        $this->limits([
            'guardrails.enabled' => false,
            'budgets.per_user_daily' => 1,
            'budgets.global_daily' => 1,
            'guardrails.chats_per_minute' => 1,
            'guardrails.tool_calls_per_minute' => 1,
            'guardrails.max_identical_tool_calls' => 1,
        ]);
        $same = $this->use('a', 'order_get', ['order' => $this->aliceOrder->id]);
        $this->model([
            LlmResponse::toolUse([$same, $this->use('b', 'order_get', ['order' => $this->aliceOrder->id]), $this->use('c', 'order_get', ['order' => $this->aliceOrder->id])], null, ['input_tokens' => 99999, 'output_tokens' => 99999]),
            LlmResponse::text('done', ['input_tokens' => 99999, 'output_tokens' => 99999]),
            LlmResponse::toolUse([$same, $this->use('b', 'order_get', ['order' => $this->aliceOrder->id]), $this->use('c', 'order_get', ['order' => $this->aliceOrder->id])]),
            LlmResponse::text('done again'),
        ]);

        $first = $this->chat();
        $second = $this->chat();

        self::assertSame('end_turn', $first->stopReason);
        self::assertSame('end_turn', $second->stopReason);
        self::assertSame(['ok', 'ok', 'ok'], array_column($first->toolCalls, 'status'));
        self::assertNull($first->guardrail);
        self::assertArrayNotHasKey('guardrail', $first->toArray());
        self::assertSame(0, $spy->resolved, 'no store access at all');
        self::assertSame([], $this->usages);
        self::assertSame([], $this->trips);
    }

    public function test_an_unusable_store_with_on_store_failure_open_runs_unmetered_and_audits_once(): void
    {
        foreach ($this->badStores() as [$label, $break]) {
            $this->trips = [];
            $this->usages = [];
            $this->limits(['guardrails.on_store_failure' => 'open']);
            $break();
            $this->model([LlmResponse::toolUse([$this->use('a', 'count_hits')], null, ['input_tokens' => 5, 'output_tokens' => 5]), LlmResponse::text('done', ['input_tokens' => 5, 'output_tokens' => 5])]);

            $result = $this->chat();

            self::assertSame('done', $result->reply, $label);
            self::assertNull($result->guardrail);
            self::assertCount(1, $this->trips);
            self::assertSame('open', $this->trips[0]['mode']);
            self::assertFalse($this->usages[0]['metered']);
            self::assertSame([], $this->usages[0]['scopes']);

            $this->app['env'] = 'testing';
            config(['ai-assistant.guardrails.store' => null]);
        }
    }

    private function flakyStore(): FlakyStore
    {
        $flaky = new FlakyStore;
        Cache::extend('flaky', fn () => new Repository($flaky));
        config(['cache.stores.flaky' => ['driver' => 'flaky'], 'ai-assistant.guardrails.store' => 'flaky']);

        return $flaky;
    }

    public function test_a_store_that_fails_mid_chat_stops_before_the_next_call_when_closed(): void
    {
        $flaky = $this->flakyStore();
        $this->addRoute('__t/break', static function () use ($flaky) {
            $flaky->failIncrement = true;

            return response()->json(['ok' => true]);
        });
        $this->addTools($this->handTool('break_store', '__t/break'));
        $this->model([LlmResponse::toolUse([$this->use('a', 'break_store')], null, ['input_tokens' => 10, 'output_tokens' => 10])]);

        $result = $this->chat();

        self::assertSame('guardrails_unavailable', $result->stopReason);
        self::assertFalse($result->guardrail['before_model']);
        self::assertCount(1, $this->llm->requests);
        self::assertSame('ok', $result->toolCalls[0]['status']);
    }

    public function test_a_store_that_fails_mid_chat_continues_unmetered_when_open(): void
    {
        $this->limits(['guardrails.on_store_failure' => 'open']);
        $flaky = $this->flakyStore();
        $this->addRoute('__t/break', static function () use ($flaky) {
            $flaky->failIncrement = true;

            return response()->json(['ok' => true]);
        });
        $this->addTools($this->handTool('break_store', '__t/break'));
        $this->model([
            LlmResponse::toolUse([$this->use('a', 'break_store')], null, ['input_tokens' => 10, 'output_tokens' => 10]),
            LlmResponse::text('still answering', ['input_tokens' => 10, 'output_tokens' => 10]),
        ]);

        $result = $this->chat();

        self::assertSame('still answering', $result->reply);
        self::assertCount(2, $this->llm->requests);
        self::assertCount(1, $this->trips);
        self::assertSame('open', $this->trips[0]['mode']);
        self::assertFalse($this->usages[0]['metered']);
    }

    public function test_with_every_store_backed_limit_at_zero_the_cache_is_never_touched(): void
    {
        $spy = new FakeCacheFactory(new FlakyStore);
        $this->app->instance(CacheFactory::class, $spy);
        $this->limits(['budgets.per_user_daily' => 0, 'guardrails.tool_calls_per_minute' => 0]);
        $this->model([LlmResponse::toolUse([$this->use('a', 'count_hits')]), LlmResponse::text('ok')]);

        $result = $this->chat();

        self::assertSame('ok', $result->reply);
        self::assertSame(0, $spy->resolved);
        self::assertFalse($this->app->make(GuardrailConfig::class)->storeBacked());
        self::assertCount(1, $this->usages, 'usage is still recorded');
    }

    // ---- loop guards ---------------------------------------------------------------------------------------------

    public function test_the_third_identical_call_is_refused_and_the_second_refusal_stops_the_chat(): void
    {
        $this->model([
            LlmResponse::toolUse([$this->use('a', 'order_get', ['order' => $this->aliceOrder->id]), $this->use('b', 'order_get', ['order' => $this->aliceOrder->id]), $this->use('c', 'order_get', ['order' => $this->aliceOrder->id])]),
            LlmResponse::toolUse([$this->use('d', 'order_get', ['order' => $this->aliceOrder->id])]),
            LlmResponse::text('never reached'),
        ]);

        $result = $this->chat();

        self::assertSame('loop_detected', $result->stopReason);
        self::assertSame(Orchestrator::LIMIT_REPLY, $result->reply);
        self::assertSame(['status' => 'loop_detected', 'scope' => null, 'retry_after' => null, 'before_model' => false], $result->guardrail);
        self::assertSame(['status' => 'loop_detected'], $result->toArray()['guardrail']);
        self::assertSame(['ok', 'ok', 'repeated_call', 'repeated_call'], array_column($result->toolCalls, 'status'));
        self::assertCount(2, $this->llm->requests);

        $refused = json_decode($this->llm->requests[1]->messages[2]->content[2]['content'], true);
        self::assertSame('repeated_call', $refused['status']);
        self::assertSame(['repeated_call', 'repeated_call', 'loop_detected'], array_column($this->trips, 'reason'));
    }

    public function test_a_single_refusal_does_not_stop_the_chat_and_key_order_is_irrelevant(): void
    {
        $this->model([
            LlmResponse::toolUse([$this->use('a', 'order_list', ['status' => 'open', 'page' => 1]), $this->use('b', 'order_list', ['page' => 1, 'status' => 'open']), $this->use('c', 'order_list', ['status' => 'open', 'page' => 1])]),
            LlmResponse::text('answered from the earlier result'),
        ]);

        $result = $this->chat();

        self::assertSame('end_turn', $result->stopReason);
        self::assertNull($result->guardrail);
        self::assertSame('repeated_call', $result->toolCalls[2]['status']);
    }

    public function test_a_tool_that_keeps_failing_is_refused_and_an_ok_resets_the_streak(): void
    {
        $this->limits(['guardrails.max_identical_tool_calls' => 0]);
        $bob = ['order' => $this->bobOrder->id];
        $mine = ['order' => $this->aliceOrder->id];
        $this->model([
            LlmResponse::toolUse([$this->use('a', 'order_get', $bob), $this->use('b', 'order_get', $bob), $this->use('c', 'order_get', $mine), $this->use('d', 'order_get', $bob), $this->use('e', 'order_get', $bob)]),
            LlmResponse::toolUse([$this->use('f', 'order_get', $bob), $this->use('g', 'order_get', $bob)]),
            LlmResponse::text('gave up'),
        ]);

        $result = $this->chat();

        self::assertSame(['forbidden', 'forbidden', 'ok', 'forbidden', 'forbidden', 'forbidden', 'tool_failing'], array_column($result->toolCalls, 'status'));
        self::assertSame('end_turn', $result->stopReason, 'one refusal lets the model recover');
    }

    public function test_guards_are_off_when_configured_to_zero(): void
    {
        $this->limits(['guardrails.max_identical_tool_calls' => 0, 'guardrails.max_consecutive_tool_errors' => 0]);
        $same = $this->use('a', 'count_hits');
        $this->model([
            LlmResponse::toolUse([$same, ['id' => 'b'] + $same, ['id' => 'c'] + $same]),
            LlmResponse::text('ok'),
        ]);

        $result = $this->chat();

        self::assertSame('end_turn', $result->stopReason);
        self::assertCount(3, $this->hits);
    }

    // ---- rate limits ---------------------------------------------------------------------------------------------

    public function test_the_tool_call_rate_limit_refuses_the_call_and_stops_the_chat(): void
    {
        $this->limits(['guardrails.tool_calls_per_minute' => 2, 'guardrails.max_identical_tool_calls' => 0]);
        $this->model([
            LlmResponse::toolUse([$this->use('a', 'count_hits'), $this->use('b', 'count_hits'), $this->use('c', 'count_hits'), $this->use('d', 'count_hits')]),
        ]);

        $result = $this->chat();

        self::assertSame('rate_limited', $result->stopReason);
        self::assertSame(Orchestrator::LIMIT_REPLY, $result->reply);
        self::assertSame('user', $result->guardrail['scope']);
        self::assertGreaterThan(0, $result->guardrail['retry_after']);
        self::assertFalse($result->guardrail['before_model']);
        self::assertSame(['ok', 'ok', 'tool_rate_limited', 'limit_reached'], array_column($result->toolCalls, 'status'));
        self::assertCount(2, $this->hits, 'the refused call never reached the route');
        self::assertSame('tool_calls_per_minute', $this->trips[0]['reason']);

        // After the minute the limit is gone.
        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $this->model([LlmResponse::toolUse([$this->use('a', 'count_hits')]), LlmResponse::text('fine')]);
        self::assertSame('fine', $this->chat()->reply);
    }

    public function test_the_chat_rate_limit_answers_429_with_retry_after(): void
    {
        $this->limits(['guardrails.chats_per_minute' => 1]);
        $this->model([LlmResponse::text('first')]);

        $this->http()->assertOk();

        $second = $this->http();
        $second->assertStatus(429);
        self::assertSame('rate_limited', $second->json('status'));
        self::assertSame('user', $second->json('scope'));
        self::assertSame(Orchestrator::LIMIT_REPLY, $second->json('message'));
        $retry = (int) $second->headers->get('Retry-After');
        self::assertGreaterThanOrEqual(1, $retry);
        self::assertLessThanOrEqual(60, $retry);
        self::assertSame($retry, $second->json('retry_after'));
        self::assertCount(1, $this->llm->requests);

        // Another user has their own allowance.
        $this->model([LlmResponse::text('bob')]);
        $this->http('hi', $this->bob)->assertOk();
    }

    // ---- compatibility and wiring ---------------------------------------------------------------------------------

    public function test_chat_completed_is_unchanged_and_without_a_guardrail_the_result_has_no_guardrail_key(): void
    {
        $records = new \ArrayObject;
        $this->app['events']->listen(ChatCompleted::class, static function ($e) use ($records): void {
            $records[] = $e->record;
        });
        $this->model([LlmResponse::text('ok', ['input_tokens' => 3, 'output_tokens' => 4])]);

        $result = $this->chat();

        self::assertSame(['chat_id', 'user_id', 'iterations', 'tool_calls', 'stop_reason', 'usage'], array_keys($records[0]));
        self::assertSame(['reply', 'tool_calls', 'chat_id'], array_keys($result->toArray()));
        self::assertNull($result->guardrail);
    }

    public function test_the_guardrail_collaborators_are_not_shared_and_hold_no_static_state(): void
    {
        self::assertNotSame($this->app->make(Guardrails::class), $this->app->make(Guardrails::class));
        self::assertNotSame($this->app->make(Orchestrator::class), $this->app->make(Orchestrator::class));

        foreach (glob(dirname(__DIR__, 3).'/src/Guardrails/*.php') ?: [] as $file) {
            $class = 'MohamedFayez\\AiAssistant\\Guardrails\\'.basename($file, '.php');
            self::assertSame([], (new \ReflectionClass($class))->getStaticProperties(), $class);
        }
    }

    public function test_a_chat_that_is_refused_before_the_model_still_audits_chat_completed(): void
    {
        $records = new \ArrayObject;
        $this->app['events']->listen(ChatCompleted::class, static function ($e) use ($records): void {
            $records[] = $e->record;
        });
        $this->limits(['budgets.per_user_daily' => 1000]);
        $this->burn(1000);
        $this->model([]);

        $this->chat();

        self::assertSame('budget_exceeded', $records[0]['stop_reason']);
        self::assertSame(0, $records[0]['iterations']);
        self::assertSame([], $this->usages);
    }
}
