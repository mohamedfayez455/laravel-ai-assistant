<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests;

use Fixtures\GatewayShop\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use MohamedFayez\AiAssistant\Audit\Events\GuardrailTripped;
use MohamedFayez\AiAssistant\Audit\Events\UsageRecorded;
use MohamedFayez\AiAssistant\Chat\ChatResult;
use MohamedFayez\AiAssistant\Chat\SystemPrompt;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Guardrails\BudgetLedger;
use MohamedFayez\AiAssistant\Guardrails\TokenCounter;
use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmRequest;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Llm\Message;
use MohamedFayez\AiAssistant\Testing\FakeLlmProvider;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * GatewayShop with the chat endpoint on, the array cache store (usable under `testing`), a scripted model and the guardrail
 * audit events captured.
 */
abstract class GuardrailsTestCase extends GatewayShopTestCase
{
    protected FakeLlmProvider $llm;

    /** @var list<array<string, mixed>> */
    protected array $trips = [];

    /** @var list<array<string, mixed>> */
    protected array $usages = [];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('ai-assistant.http.enabled', true);
        $app['config']->set('ai-assistant.http.middleware', ['web', 'auth']);
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-05-10 12:00:00', 'UTC'));

        Event::listen(GuardrailTripped::class, function (GuardrailTripped $e): void {
            $this->trips[] = $e->record;
        });
        Event::listen(UsageRecorded::class, function (UsageRecorded $e): void {
            $this->usages[] = $e->record;
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  list<LlmResponse|callable>  $script
     */
    protected function model(array $script): FakeLlmProvider
    {
        $this->llm = new FakeLlmProvider($script);
        $this->app->instance(LlmProvider::class, $this->llm);

        return $this->llm;
    }

    /**
     * @param  array<string, mixed>  $values  budgets.* and guardrails.* keys, e.g. ['budgets.per_user_daily' => 10]
     */
    protected function limits(array $values): void
    {
        foreach ($values as $key => $value) {
            config(['ai-assistant.'.$key => $value]);
        }
    }

    protected function chat(string $text = 'What is my order?', ?User $as = null): ChatResult
    {
        return AiAssistant::chat([['role' => 'user', 'content' => $text]], $as ?? $this->alice);
    }

    /**
     * @return TestResponse
     */
    protected function http(string $text = 'What is my order?', ?User $as = null)
    {
        return $this->actingAs($as ?? $this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => $text]]]);
    }

    /**
     * What the first model call of a chat reserves for this user: the input estimate plus max_tokens.
     */
    protected function firstReserve(string $text = 'What is my order?', ?User $as = null): int
    {
        $ctx = GuardAuthContext::for($as ?? $this->alice, null);
        $request = new LlmRequest(SystemPrompt::build(null), [Message::user($text)], $this->app->make(ToolRegistry::class)->forContext($ctx), 1024);

        return $this->app->make(TokenCounter::class)->estimateInput($request) + 1024;
    }

    protected function ledger(): BudgetLedger
    {
        return $this->app->make(BudgetLedger::class);
    }

    /**
     * Tokens used today by a user (the user scope only).
     */
    protected function usedBy(?User $user = null): int
    {
        $scopes = $this->ledger()->scopesFor(GuardAuthContext::for($user ?? $this->alice, null));

        return $this->ledger()->used($scopes[0]);
    }

    /**
     * Spend tokens of every scope that applies to this user, as another chat of theirs would.
     */
    protected function burn(int $tokens, ?User $user = null): void
    {
        $scopes = $this->ledger()->scopesFor(GuardAuthContext::for($user ?? $this->alice, null));
        $this->ledger()->commit($this->ledger()->reserve($scopes, 1), $tokens);
    }

    /**
     * @return list<array<string, mixed>> the content blocks of the last message of the transcript
     */
    protected function lastBlocks(ChatResult $result): array
    {
        return end($result->messages)['content'];
    }
}
