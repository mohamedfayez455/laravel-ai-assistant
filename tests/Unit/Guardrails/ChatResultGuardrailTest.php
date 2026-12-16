<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Guardrails;

use MohamedFayez\AiAssistant\Chat\ChatResult;
use PHPUnit\Framework\TestCase;

final class ChatResultGuardrailTest extends TestCase
{
    public function test_toarray_has_a_guardrail_key_only_when_one_is_set_and_never_before_model(): void
    {
        $plain = new ChatResult('r', [], [], 'end_turn', [], 'abc');
        self::assertNull($plain->guardrail);
        self::assertSame(['reply', 'tool_calls', 'chat_id'], array_keys($plain->toArray()));

        $budget = new ChatResult('r', [], [], 'budget_exceeded', [], 'abc', [], [], ['status' => 'budget_exceeded', 'scope' => 'shared', 'retry_after' => 30, 'before_model' => true]);
        self::assertSame(['status' => 'budget_exceeded', 'scope' => 'shared', 'retry_after' => 30], $budget->toArray()['guardrail']);

        $loop = new ChatResult('r', [], [], 'loop_detected', [], 'abc', [], [], ['status' => 'loop_detected', 'scope' => null, 'retry_after' => null, 'before_model' => false]);
        self::assertSame(['status' => 'loop_detected'], $loop->toArray()['guardrail']);
    }
}
