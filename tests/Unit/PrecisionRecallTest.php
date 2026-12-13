<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Support\OperationMetrics;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Measures discovery accuracy against the hand-labelled ground truth of each
 * fixture. These numbers are real (operation-level precision/recall), not
 * claimed — the test prints the misses so regressions are legible.
 */
final class PrecisionRecallTest extends TestCase
{
    use DiscoversFixtures;

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function fixtures(): array
    {
        return [
            'CleanShop' => ['CleanShop', ['routes/api.php', 'routes/web.php']],
            'LegacyShop' => ['LegacyShop', ['routes/web.php']],
        ];
    }

    /**
     * The annotation serves PHPUnit 9; the attribute serves PHPUnit 10+.
     *
     * @dataProvider fixtures
     *
     * @param  list<string>  $routeFiles
     *
     * @dataProvider fixtures
     */
    #[DataProvider('fixtures')]
    public function test_discovery_matches_ground_truth(string $name, array $routeFiles): void
    {
        $result = $this->discoverFixture($name, $routeFiles);
        $discovered = array_map(static fn ($o) => $o->slug, $result->operations);
        $expected = array_keys($this->groundTruth($name));

        $metrics = OperationMetrics::compare($expected, $discovered);

        self::assertSame(
            1.0,
            $metrics->recall,
            "{$name}: missed operations ".implode(', ', $metrics->missed),
        );
        self::assertSame(
            1.0,
            $metrics->precision,
            "{$name}: extra (false-positive) operations ".implode(', ', $metrics->extra),
        );
    }

    /**
     * @dataProvider fixtures
     *
     * @param  list<string>  $routeFiles
     *
     * @dataProvider fixtures
     */
    #[DataProvider('fixtures')]
    public function test_discovered_kinds_match_ground_truth(string $name, array $routeFiles): void
    {
        $result = $this->discoverFixture($name, $routeFiles);

        foreach ($this->groundTruth($name) as $slug => $expectations) {
            if (! isset($expectations['kind'])) {
                continue;
            }

            $op = $this->operation($result, $slug);
            self::assertNotNull($op, "Expected operation {$slug} not found");
            self::assertSame($expectations['kind'], $op->kind, "kind mismatch for {$slug}");
        }
    }

    /**
     * @dataProvider fixtures
     *
     * @param  list<string>  $routeFiles
     *
     * @dataProvider fixtures
     */
    #[DataProvider('fixtures')]
    public function test_eligibility_matches_ground_truth(string $name, array $routeFiles): void
    {
        $result = $this->discoverFixture($name, $routeFiles);

        foreach ($this->groundTruth($name) as $slug => $expectations) {
            $op = $this->operation($result, $slug);
            self::assertNotNull($op, "Expected operation {$slug} not found");

            if (isset($expectations['read_ok'])) {
                self::assertSame($expectations['read_ok'], $op->eligibility->readOk, "read_ok mismatch for {$slug}");
            }
            if (isset($expectations['write_ok'])) {
                self::assertSame($expectations['write_ok'], $op->eligibility->writeOk, "write_ok mismatch for {$slug}");
            }
        }
    }
}
