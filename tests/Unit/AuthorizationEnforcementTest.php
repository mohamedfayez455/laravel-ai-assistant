<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\StaticRouteProvider;
use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\DiscoveryEngine;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An authorization call only counts when it is really enforced (unconditional, or the right-polarity condition of a
 * top-level denying `if`/abort_if/abort_unless); first-class callable syntax must never crash the analysis.
 */
final class AuthorizationEnforcementTest extends TestCase
{
    use DiscoversFixtures;

    /**
     * @return array<string, array{0: string}>
     */
    public static function enforced(): array
    {
        return [
            '$this->authorize() at the top' => ['authorizeTop'],
            'if (! Gate::allows()) abort' => ['gateAllowsAbort'],
            'if (Gate::denies()) abort' => ['gateDeniesAbort'],
            'abort_unless($user->can())' => ['canAbortUnless'],
            'abort_if($user->cannot())' => ['cannotAbortIf'],
        ];
    }

    /** @dataProvider enforced */
    #[DataProvider('enforced')]
    public function test_enforced_checks_stay_strong(string $method): void
    {
        self::assertTrue($this->strongAuthz($this->op($method)), $method);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notEnforced(): array
    {
        return [
            'discarded can() result' => ['discardedCan'],
            'can() in a non-denying if' => ['nonDenyingIf'],
            'authorize() inside a branch' => ['conditionalAuthorize'],
            'if (Gate::allows()) abort (inverted)' => ['invertedAllows'],
            'if (! Gate::denies()) abort (inverted)' => ['invertedDenies'],
            'abort_if($user->can()) (inverted)' => ['invertedAbortIf'],
            '&& request input in the denial condition' => ['andBypass'],
            'early return before the check' => ['earlyReturnBefore'],
        ];
    }

    /** @dataProvider notEnforced */
    #[DataProvider('notEnforced')]
    public function test_unenforced_checks_are_only_weak(string $method): void
    {
        $op = $this->op($method);

        self::assertFalse($this->strongAuthz($op), $method);
        self::assertFalse($op->eligibility->writeOk, $method);
    }

    public function test_first_class_callables_never_crash_discovery(): void
    {
        $base = $this->fixtureBase('CallableShop');
        $index = CodebaseIndex::build($base, [$base.'/app']);
        $provider = new StaticRouteProvider($base, ['routes/web.php']);

        $result = (new DiscoveryEngine($provider, $index, $base))->discover();

        self::assertCount(3, $result->operations);

        foreach ($result->operations as $op) {
            foreach ($op->evidence as $e) {
                self::assertStringNotContainsString('Analysis step', $e->statement, $op->slug);
            }
        }
    }

    public function test_a_failing_analyzer_is_recorded_and_credits_nothing(): void
    {
        $base = $this->fixtureBase('CallableShop');
        $index = CodebaseIndex::build($base, [$base.'/app']);
        $provider = new StaticRouteProvider($base, ['routes/web.php']);
        $boom = new class implements Analyzer
        {
            public function analyze(OperationDraft $draft, AnalysisContext $context): void
            {
                throw new \RuntimeException('boom');
            }
        };

        $result = (new DiscoveryEngine($provider, $index, $base, [$boom]))->discover();

        self::assertCount(3, $result->operations);
        foreach ($result->operations as $op) {
            self::assertStringContainsString('Analysis step', implode(' ', array_map(static fn ($e): string => $e->statement, $op->evidence)));
            self::assertFalse($op->eligibility->readOk);
        }
    }

    private function op(string $method): BusinessOperation
    {
        $result = $this->discoverFixture('AuthzGateShop', ['routes/web.php']);

        foreach ($result->operations as $op) {
            foreach ($op->entryPoints as $entry) {
                if ($entry->controllerMethod === $method) {
                    return $op;
                }
            }
        }

        self::fail("No operation for {$method}");
    }

    private function strongAuthz(BusinessOperation $op): bool
    {
        foreach ($op->evidenceByCategory(EvidenceCategory::Authorization) as $e) {
            if ($e->strength === EvidenceStrength::StrongInference || $e->strength === EvidenceStrength::VerifiedFact) {
                return true;
            }
        }

        return false;
    }
}
