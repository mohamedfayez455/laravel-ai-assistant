<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fail-safe write detection: only receivers positively known to be non-data are
 * dropped; uncertain receivers still count as writes, with weak evidence.
 * (Non-data receivers — Cache/Storage/$request/collect — are covered in SafetyTest.)
 */
final class WriteDetectionTest extends TestCase
{
    use DiscoversFixtures;

    private DiscoveryResult $result;

    protected function setUp(): void
    {
        parent::setUp();
        $this->result = $this->discoverFixtureOnce('WriteShop', ['routes/web.php']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}> method, kind, strength
     */
    public static function cases(): array
    {
        $strong = EvidenceStrength::VerifiedFact;
        $weak = EvidenceStrength::WeakInference;

        return [
            'interface-typed repo delete' => ['interfaceRepo', OperationKind::Destructive, $weak],
            'service -> repo delete (depth exhausted)' => ['serviceDepth', OperationKind::Destructive, $weak],
            'foreach over model query' => ['foreachDelete', OperationKind::Destructive, $strong],
            '->each(fn) delete' => ['eachDelete', OperationKind::Destructive, $weak],
            'tap($order)->update()' => ['tapUpdate', OperationKind::Write, $strong],
            '$m = repo->find(); $m->delete()' => ['repoFindDelete', OperationKind::Destructive, $weak],
            'vendor-parent model create' => ['vendorModelCreate', OperationKind::Write, $strong],
            'vendor-parent model delete' => ['vendorModelDelete', OperationKind::Destructive, $strong],
            'unjudgeable vendor parent delete' => ['unjudgeableVendorDelete', OperationKind::Destructive, $weak],
            'DatabaseManager table()->delete()' => ['dbManagerDelete', OperationKind::Destructive, $strong],
            'request()->user()->delete()' => ['requestUserDelete', OperationKind::Destructive, $strong],
            'Model::destroy($ids)' => ['destroyIds', OperationKind::Destructive, $strong],
            '$order->fill()->save()' => ['fillSave', OperationKind::Write, $strong],
        ];
    }

    /** @dataProvider cases */
    #[DataProvider('cases')]
    public function test_write_is_detected(string $method, string $kind, string $strength): void
    {
        $op = $this->byMethod($method);

        self::assertSame($kind, $op->kind);

        $effects = $op->evidenceByCategory(EvidenceCategory::SideEffect);
        self::assertNotSame([], $effects, 'a write signal must be visible');

        foreach ($effects as $effect) {
            self::assertNotSame([], $effect->citations);
        }

        $strengths = array_unique(array_map(fn ($e) => $e->strength, $effects));
        self::assertSame([$strength], array_values($strengths));

        // GET routes: only confirmed writes raise a conflict; weak ones never do.
        self::assertSame($strength === EvidenceStrength::VerifiedFact, $op->hasConflict());
    }

    private function byMethod(string $controllerMethod): BusinessOperation
    {
        foreach ($this->result->operations as $op) {
            foreach ($op->entryPoints as $route) {
                if ($route->controllerMethod === $controllerMethod) {
                    return $op;
                }
            }
        }

        self::fail("No operation for {$controllerMethod}");
    }
}
