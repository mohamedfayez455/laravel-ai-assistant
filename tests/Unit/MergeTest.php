<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Contracts\RouteProvider;
use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Analyzers\MiddlewareAnalyzer;
use MohamedFayez\AiAssistant\Discovery\CompletenessEvaluator;
use MohamedFayez\AiAssistant\Discovery\DiscoveryEngine;
use MohamedFayez\AiAssistant\Discovery\EligibilityEvaluator;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\EntryPoint;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use PHPUnit\Framework\TestCase;

final class MergeTest extends TestCase
{
    private const SERVICE = 'App\\Services\\OrderService::cancel';

    /**
     * @param  list<string>  $middleware
     */
    private function draft(string $slug, string $uri, array $middleware): OperationDraft
    {
        $index = CodebaseIndex::build('/nonexistent', []);
        $draft = new OperationDraft($slug);
        $draft->primaryServiceMethod = self::SERVICE;
        $draft->kind = OperationKind::Write;
        $draft->entryPoints[] = new EntryPoint('route', ['POST'], $uri, null, 'App\\Http\\Controllers\\OrderController', $slug, false, $middleware);
        (new MiddlewareAnalyzer)->analyze($draft, new AnalysisContext($index, '/nonexistent'));

        return $draft;
    }

    /**
     * @param  list<OperationDraft>  $drafts
     * @return list<OperationDraft>
     */
    private function merge(array $drafts): array
    {
        $engine = new DiscoveryEngine(
            new class implements RouteProvider
            {
                public function routes(): array
                {
                    return [];
                }
            },
            CodebaseIndex::build('/nonexistent', []),
            '/nonexistent',
        );
        $method = new \ReflectionMethod($engine, 'mergeByServiceMethod');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        return $method->invoke($engine, $drafts);
    }

    public function test_merge_of_protected_and_open_routes_surfaces_auth_conflict(): void
    {
        $merged = $this->merge([
            $this->draft('cancel', 'orders/cancel', ['auth']),
            $this->draft('cancelPublic', 'public/cancel', []),
        ]);

        self::assertCount(1, $merged);
        $conflicts = array_filter($merged[0]->evidenceInCategory(EvidenceCategory::Authentication), static fn ($e) => $e->isConflict());
        self::assertNotEmpty($conflicts);
        self::assertNotEmpty(array_values($conflicts)[0]->citations);

        $eligibility = (new EligibilityEvaluator)->evaluate($merged[0], (new CompletenessEvaluator)->evaluate($merged[0]));
        self::assertFalse($eligibility->writeOk);
        self::assertFalse($eligibility->readOk);
    }

    public function test_merge_of_consistently_protected_routes_has_no_conflict(): void
    {
        $merged = $this->merge([
            $this->draft('cancel', 'orders/cancel', ['auth']),
            $this->draft('cancelAlt', 'v2/cancel', ['auth:sanctum']),
        ]);

        foreach ($merged[0]->evidence as $e) {
            self::assertFalse($e->isConflict());
        }
    }

    public function test_merge_propagates_destructive_and_write_flags(): void
    {
        $a = $this->draft('cancel', 'orders/cancel', ['auth']);
        $b = $this->draft('cancelAlt', 'v2/cancel', ['auth']);
        $b->writesData = true;
        $b->hasDestructiveWrite = true;

        $merged = $this->merge([$a, $b]);

        self::assertTrue($merged[0]->writesData);
        self::assertTrue($merged[0]->hasDestructiveWrite);
    }

    public function test_inherited_auth_conflict_is_not_duplicated_after_merge(): void
    {
        $a = $this->draft('cancel', 'orders/cancel', ['auth']);
        $a->entryPoints[] = new EntryPoint('route', ['POST'], 'open/cancel', null, 'App\\Http\\Controllers\\OrderController', 'cancel', false, []);
        $a->evidence = [];
        (new MiddlewareAnalyzer)->analyze($a, new AnalysisContext(CodebaseIndex::build('/nonexistent', []), '/nonexistent'));
        $b = $this->draft('cancelAlt', 'v2/cancel', ['auth']);

        $merged = $this->merge([$a, $b]);

        $conflicts = array_filter($merged[0]->evidenceInCategory(EvidenceCategory::Authentication), static fn ($e) => $e->isConflict());
        self::assertCount(1, $conflicts);
    }
}
