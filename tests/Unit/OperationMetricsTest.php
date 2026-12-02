<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Support\OperationMetrics;
use PHPUnit\Framework\TestCase;

final class OperationMetricsTest extends TestCase
{
    public function test_it_computes_precision_recall_and_diffs(): void
    {
        $metrics = OperationMetrics::compare(
            expectedSlugs: ['order.list', 'order.get', 'order.cancel'],
            discoveredSlugs: ['order.list', 'order.get', 'order.delete'],
        );

        self::assertEqualsWithDelta(2 / 3, $metrics->precision, 0.0001);
        self::assertEqualsWithDelta(2 / 3, $metrics->recall, 0.0001);
        self::assertSame(['order.cancel'], $metrics->missed);
        self::assertSame(['order.delete'], $metrics->extra);
    }

    public function test_perfect_match_scores_one(): void
    {
        $metrics = OperationMetrics::compare(['a', 'b'], ['b', 'a']);

        self::assertSame(1.0, $metrics->precision);
        self::assertSame(1.0, $metrics->recall);
        self::assertSame(1.0, $metrics->f1());
        self::assertSame([], $metrics->missed);
    }

    public function test_empty_discovery_scores_zero(): void
    {
        $metrics = OperationMetrics::compare(['a'], []);

        self::assertSame(0.0, $metrics->precision);
        self::assertSame(0.0, $metrics->recall);
    }
}
