<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use MohamedFayez\AiAssistant\Review\OverrideSet;
use MohamedFayez\AiAssistant\Review\WriteGate;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use MohamedFayez\AiAssistant\Tools\ManifestPublisher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 1.6.1: every Eloquent/query-builder method that deletes rows classifies a POST/PATCH route as destructive, so it
 * is refused by the write gate and skipped by the publisher (never a publishable write).
 */
final class DeleteQuietlyDestructiveTest extends TestCase
{
    use DiscoversFixtures;

    /**
     * @return array<string, array{0: string, 1: string}> controller method, expected kind
     */
    public static function deletingActions(): array
    {
        return [
            '$order->deleteQuietly()' => ['quietDelete', OperationKind::Destructive],
            '$order->forceDeleteQuietly()' => ['quietForceDelete', OperationKind::Destructive],
            '$order->deleteOrFail()' => ['failDelete', OperationKind::Destructive],
            'Order::forceDestroy($ids)' => ['forceDestroyIds', OperationKind::Destructive],
            'Order::truncate()' => ['truncateAll', OperationKind::Destructive],
            'control: $order->updateQuietly()' => ['quietUpdate', OperationKind::Write],
        ];
    }

    /** @dataProvider deletingActions */
    #[DataProvider('deletingActions')]
    public function test_deleting_methods_classify_as_destructive(string $method, string $kind): void
    {
        self::assertSame($kind, $this->operationFor($method)->kind);
    }

    /** @dataProvider deletingActions */
    #[DataProvider('deletingActions')]
    public function test_destructive_operations_are_refused_by_the_write_gate_and_the_publisher(string $method, string $kind): void
    {
        if ($kind !== OperationKind::Destructive) {
            self::assertSame(OperationKind::Write, $this->operationFor($method)->kind);

            return;
        }

        $op = $this->operationFor($method)->toArray();

        self::assertSame($kind, $op['kind']);
        self::assertStringContainsString('kind=destructive', (string) (new WriteGate)->refusal($op));

        // A developer sign-off (even a well-formed one) cannot publish it.
        $overrides = OverrideSet::fromArray(['schema_version' => OverrideSet::SCHEMA_VERSION, 'overrides' => [
            $op['slug'] => [
                'write_signoff' => ['reason' => 'Reviewed by the shop team: this is fine.', 'evidence_digest' => 'sha256:'.str_repeat('a', 64)],
                'fingerprint' => [
                    'action' => 'x', 'auth_guards' => [], 'method' => 'POST', 'path_params' => [],
                    'query_params' => [], 'route_name' => null, 'uri' => 'x', 'body_params' => [],
                ],
            ],
        ]]);

        $report = ['meta' => ['schema_version' => '1.0'], 'operations' => [$op]];
        $manifest = (new ManifestPublisher(new Router(new Dispatcher), ['allow_writes' => true], 'v1.6.1', str_repeat('k', 32)))
            ->publish($report, 'r.json', 'abc', '2026-01-01T00:00:00Z', $overrides);

        self::assertSame([], $manifest->tools);
        self::assertSame([['slug' => $op['slug'], 'reason' => 'kind=destructive']], $manifest->skipped);
    }

    private function operationFor(string $controllerMethod): BusinessOperation
    {
        foreach ($this->discoverFixtureOnce('WriteShop', ['routes/web.php'])->operations as $op) {
            foreach ($op->entryPoints as $route) {
                if ($route->controllerMethod === $controllerMethod) {
                    return $op;
                }
            }
        }

        self::fail("No operation for {$controllerMethod}");
    }
}
