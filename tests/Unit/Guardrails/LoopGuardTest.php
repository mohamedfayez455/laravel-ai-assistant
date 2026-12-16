<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Guardrails;

use MohamedFayez\AiAssistant\Execution\ToolResult;
use MohamedFayez\AiAssistant\Guardrails\LoopGuard;
use PHPUnit\Framework\TestCase;

final class LoopGuardTest extends TestCase
{
    private function ok(): ToolResult
    {
        return new ToolResult(true, 'ok', 200);
    }

    public function test_the_third_identical_call_is_refused_and_a_refused_call_is_not_counted(): void
    {
        $g = new LoopGuard(2, 3);

        self::assertNull($g->check('order_get', ['order' => 1]));
        self::assertNull($g->check('order_get', ['order' => 1]));
        self::assertSame('repeated_call', $g->check('order_get', ['order' => 1]));
        self::assertSame('repeated_call', $g->check('order_get', ['order' => 1]));
        self::assertSame(2, $g->refusals());

        self::assertNull($g->check('order_get', ['order' => 2]), 'other arguments are another call');
        self::assertNull($g->check('order_list', ['order' => 1]), 'another tool');
    }

    public function test_key_order_and_nesting_do_not_change_identity_but_list_order_does(): void
    {
        $g = new LoopGuard(1, 0);

        self::assertNull($g->check('t', ['b' => 1, 'a' => ['y' => 2, 'x' => 1]]));
        self::assertSame('repeated_call', $g->check('t', ['a' => ['x' => 1, 'y' => 2], 'b' => 1]));
        self::assertNull($g->check('t', ['ids' => [1, 2]]));
        self::assertNull($g->check('t', ['ids' => [2, 1]]));
        self::assertSame('{"a":1,"b":2}', LoopGuard::canonical(['b' => 2, 'a' => 1]));
        self::assertSame('[3,1,2]', LoopGuard::canonical([3, 1, 2]));
        self::assertSame('[]', LoopGuard::canonical([]));
    }

    public function test_consecutive_errors_of_one_tool_refuse_it_and_an_ok_resets(): void
    {
        $g = new LoopGuard(0, 3);
        $bad = ToolResult::error('forbidden');

        foreach ([1, 2, 3] as $n) {
            self::assertNull($g->check('t', ['n' => $n]));
            $g->record('t', $bad);
        }
        self::assertSame('tool_failing', $g->check('t', ['n' => 4]));
        self::assertNull($g->check('other', []), 'other tools are unaffected');

        $g2 = new LoopGuard(0, 3);
        $g2->record('t', $bad);
        $g2->record('t', $bad);
        $g2->record('t', $this->ok());
        $g2->record('t', $bad);
        $g2->record('t', $bad);
        self::assertNull($g2->check('t', []), 'an ok in between resets the streak');
    }

    public function test_a_pending_confirmation_is_neither_an_error_nor_a_reset_but_too_many_pending_counts(): void
    {
        $g = new LoopGuard(0, 2);
        $pending = new ToolResult(false, 'pending_confirmation', 0);

        $g->record('w', ToolResult::error('forbidden'));
        $g->record('w', $pending);
        self::assertNull($g->check('w', []));
        $g->record('w', ToolResult::error('too_many_pending'));
        self::assertSame('tool_failing', $g->check('w', []));
    }

    public function test_zero_disables_each_guard(): void
    {
        $g = new LoopGuard(0, 0);

        for ($i = 0; $i < 10; $i++) {
            self::assertNull($g->check('t', []));
            $g->record('t', ToolResult::error('forbidden'));
        }
        self::assertSame(0, $g->refusals());
    }
}
