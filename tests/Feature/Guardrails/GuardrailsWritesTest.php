<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Guardrails;

use MohamedFayez\AiAssistant\Audit\Events\WriteProposed;
use MohamedFayez\AiAssistant\Chat\SystemPrompt;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Guardrails\TokenCounter;
use MohamedFayez\AiAssistant\Llm\LlmRequest;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Llm\Message;
use MohamedFayez\AiAssistant\Tests\ConfirmationTestCase;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * Guardrails and write proposals (ADR 0014 sections 5 and 6): a stop never leaves a half-executed or half-proposed write.
 */
final class GuardrailsWritesTest extends ConfirmationTestCase
{
    private function reserve(): int
    {
        $request = new LlmRequest(SystemPrompt::build(null, false, true), [Message::user('Please do it.')], $this->app->make(ToolRegistry::class)->forContext($this->ctx()), 1024);

        return $this->app->make(TokenCounter::class)->estimateInput($request) + 1024;
    }

    public function test_a_write_in_a_response_that_cannot_be_followed_up_creates_no_pending_confirmation(): void
    {
        config(['ai-assistant.budgets.per_user_daily' => $this->reserve() + 300]);
        $this->model([LlmResponse::toolUse([['id' => 'w1', 'name' => 'counter_increment', 'input' => []]], null, ['input_tokens' => 1000, 'output_tokens' => 200])]);

        $result = AiAssistant::chat([['role' => 'user', 'content' => 'Please do it.']], $this->alice);

        self::assertSame('budget_exceeded', $result->stopReason);
        self::assertSame([], $result->pendingConfirmations);
        self::assertSame([], $this->mgr()->pending($this->ctx()), 'nothing was proposed');
        self::assertSame('budget_exceeded', $result->toolCalls[0]['status']);
        self::assertSame([], $this->events(WriteProposed::class));
    }

    public function test_a_proposal_does_not_count_as_a_tool_error(): void
    {
        config(['ai-assistant.guardrails.max_identical_tool_calls' => 0, 'ai-assistant.guardrails.max_consecutive_tool_errors' => 2]);
        $call = static fn (string $id): array => ['id' => $id, 'name' => 'counter_increment', 'input' => []];
        $this->model([
            LlmResponse::toolUse([$call('a'), $call('b'), $call('c')]),
            LlmResponse::text('Waiting for your confirmation.'),
        ]);

        $result = AiAssistant::chat([['role' => 'user', 'content' => 'Please do it.']], $this->alice);

        self::assertSame('end_turn', $result->stopReason);
        self::assertSame(['pending_confirmation', 'pending_confirmation', 'pending_confirmation'], array_column($result->toolCalls, 'status'));
        self::assertCount(1, $result->pendingConfirmations, 'identical proposals are one');
        self::assertNull($result->guardrail);
    }

    public function test_the_tool_call_rate_limit_applies_to_proposals_too(): void
    {
        config(['ai-assistant.guardrails.tool_calls_per_minute' => 1, 'ai-assistant.guardrails.max_identical_tool_calls' => 0]);
        $call = static fn (string $id): array => ['id' => $id, 'name' => 'counter_increment', 'input' => []];
        $this->model([LlmResponse::toolUse([$call('a'), $call('b')])]);

        $result = AiAssistant::chat([['role' => 'user', 'content' => 'Please do it.']], $this->alice);

        self::assertSame('rate_limited', $result->stopReason);
        self::assertSame(['pending_confirmation', 'tool_rate_limited'], array_column($result->toolCalls, 'status'));
        self::assertCount(1, $result->pendingConfirmations);
    }
}
