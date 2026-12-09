<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Contracts\RouteProvider;
use MohamedFayez\AiAssistant\Discovery\Analyzers\ControllerBodyAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Analyzers\MiddlewareAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Analyzers\ParameterAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Analyzers\ReadWriteClassifier;
use MohamedFayez\AiAssistant\Discovery\Analyzers\TestCoverageAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use MohamedFayez\AiAssistant\Support\PackageVersion;

/**
 * Orchestrates discovery: cluster routes into candidate operations, enrich each
 * with deterministic analyzers, merge operations that provably delegate to the
 * same service method, then score completeness and eligibility.
 */
final class DiscoveryEngine
{
    /** @var list<Analyzer> */
    private array $analyzers;

    private CompletenessEvaluator $completenessEvaluator;

    private EligibilityEvaluator $eligibilityEvaluator;

    /**
     * @param  list<Analyzer>|null  $analyzers
     */
    public function __construct(
        private RouteProvider $routeProvider,
        private CodebaseIndex $index,
        private string $basePath,
        ?array $analyzers = null,
        private bool $ignoreVendor = true,
        ?CompletenessEvaluator $completenessEvaluator = null,
        ?EligibilityEvaluator $eligibilityEvaluator = null,
    ) {
        $this->completenessEvaluator = $completenessEvaluator ?? new CompletenessEvaluator;
        $this->eligibilityEvaluator = $eligibilityEvaluator ?? new EligibilityEvaluator;
        $this->analyzers = $analyzers ?? [
            new ParameterAnalyzer,
            new MiddlewareAnalyzer,
            new ControllerBodyAnalyzer,
            new ReadWriteClassifier,
            new TestCoverageAnalyzer,
        ];
    }

    public function discover(): DiscoveryResult
    {
        $routes = $this->routeProvider->routes();

        $clusterer = new OperationClusterer($this->index, $this->ignoreVendor);
        $drafts = $clusterer->cluster($routes);

        $context = new AnalysisContext($this->index, $this->basePath);

        foreach ($drafts as $draft) {
            foreach ($this->analyzers as $analyzer) {
                $analyzer->analyze($draft, $context);
            }
        }

        $drafts = $this->mergeByServiceMethod($drafts);
        $this->noteRelatedOperations($drafts);

        $operations = [];
        foreach ($drafts as $draft) {
            $completeness = $this->completenessEvaluator->evaluate($draft);
            $eligibility = $this->eligibilityEvaluator->evaluate($draft, $completeness);

            $operations[] = new BusinessOperation(
                slug: $draft->slug,
                title: $draft->title ?? $draft->slug,
                description: $draft->description,
                kind: $draft->kind,
                entryPoints: $draft->entryPoints,
                parameters: $draft->parameters,
                evidence: $this->dedupeEvidence($draft->evidence),
                completeness: $completeness,
                eligibility: $eligibility,
                groupingNotes: $draft->groupingNotes,
            );
        }

        $operations = $this->sortForReview($operations);

        return new DiscoveryResult(
            operations: $operations,
            skippedRoutes: $clusterer->skipped(),
            meta: [
                'generated_at' => date(DATE_ATOM),
                'base_path' => $this->basePath,
                'total_routes' => count($routes),
                'analyzed_operations' => count($operations),
                'analyzer_count' => count($this->analyzers),
                'llm_used' => false,
                'package_version' => PackageVersion::get(),
            ],
        );
    }

    /**
     * @param  list<OperationDraft>  $drafts
     * @return list<OperationDraft>
     */
    private function mergeByServiceMethod(array $drafts): array
    {
        /** @var array<string, list<OperationDraft>> $groups */
        $groups = [];
        $standalone = [];

        foreach ($drafts as $draft) {
            if ($draft->primaryServiceMethod !== null) {
                $groups[$draft->primaryServiceMethod][] = $draft;
            } else {
                $standalone[] = $draft;
            }
        }

        $result = $standalone;

        foreach ($groups as $serviceMethod => $group) {
            if (count($group) === 1) {
                $result[] = $group[0];

                continue;
            }

            $result[] = $this->mergeGroup($group, $serviceMethod);
        }

        return array_values($result);
    }

    /**
     * @param  list<OperationDraft>  $group
     */
    private function mergeGroup(array $group, string $serviceMethod): OperationDraft
    {
        $primary = $group[0];
        $mergedSlugs = [$primary->slug];

        for ($i = 1, $n = count($group); $i < $n; $i++) {
            $other = $group[$i];
            $mergedSlugs[] = $other->slug;

            $primary->entryPoints = array_merge($primary->entryPoints, $other->entryPoints);
            $primary->routes = array_merge($primary->routes, $other->routes);
            $primary->evidence = array_merge($primary->evidence, $other->evidence);
            $primary->writesData = $primary->writesData || $other->writesData;
            $primary->hasDestructiveWrite = $primary->hasDestructiveWrite || $other->hasDestructiveWrite;

            foreach ($other->parameters as $parameter) {
                $primary->addParameter($parameter);
            }
            foreach ($other->groupingNotes as $note) {
                $primary->addGroupingNote($note);
            }

            if ($this->kindRank($other->kind) > $this->kindRank($primary->kind)) {
                $primary->kind = $other->kind;
            }
        }

        // Auth posture was only checked per draft; re-check across the merged entry points.
        // Drop conflicts inherited from source drafts so one conflict covers all entries.
        $primary->evidence = array_values(array_filter(
            $primary->evidence,
            static fn (Evidence $e): bool => ! ($e->category === EvidenceCategory::Authentication && $e->isConflict()),
        ));
        (new MiddlewareAnalyzer)->detectAuthConflict($primary);

        $primary->addEvidence(Evidence::strong(
            EvidenceCategory::Grouping,
            'Merged '.count($group).' operations that delegate to the same service method '.$serviceMethod.': '.implode(', ', $mergedSlugs).'.',
            [new Citation(file: 'service', method: $serviceMethod)],
        ));
        $primary->addGroupingNote('Merged on shared service method '.$serviceMethod.' (strong inference).');

        return $primary;
    }

    /**
     * Conservative non-merge: flag operations on the same service class (but a
     * different method) as related, without merging them.
     *
     * @param  list<OperationDraft>  $drafts
     */
    private function noteRelatedOperations(array $drafts): void
    {
        /** @var array<string, list<OperationDraft>> $byServiceClass */
        $byServiceClass = [];

        foreach ($drafts as $draft) {
            if ($draft->primaryServiceMethod !== null) {
                $class = explode('::', $draft->primaryServiceMethod)[0];
                $byServiceClass[$class][] = $draft;
            }
        }

        foreach ($byServiceClass as $class => $related) {
            if (count($related) < 2) {
                continue;
            }

            foreach ($related as $draft) {
                $others = array_values(array_filter(
                    array_map(static fn (OperationDraft $d): string => $d->slug, $related),
                    static fn (string $slug): bool => $slug !== $draft->slug,
                ));

                if ($others !== []) {
                    $draft->addGroupingNote(
                        'Related to '.implode(', ', $others).' (same service class '.$this->short($class).', different method) — kept separate: no shared service method.'
                    );
                }
            }
        }
    }

    /**
     * @param  list<Evidence>  $evidence
     * @return list<Evidence>
     */
    private function dedupeEvidence(array $evidence): array
    {
        $seen = [];
        $result = [];

        foreach ($evidence as $item) {
            $key = $item->category.'|'.$item->strength.'|'.$item->statement;

            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * Exceptions first: conflicts, then low completeness, then writes before reads.
     *
     * @param  list<BusinessOperation>  $operations
     * @return list<BusinessOperation>
     */
    private function sortForReview(array $operations): array
    {
        $key = fn (BusinessOperation $op): array => [
            $op->hasConflict() ? 0 : 1,          // conflicts first
            -$this->kindRank($op->kind),         // writes/destructive before reads
            $op->completeness->score(),          // lower completeness first
            $op->slug,                           // stable tiebreak
        ];

        usort($operations, static fn (BusinessOperation $a, BusinessOperation $b): int => $key($a) <=> $key($b));

        return array_values($operations);
    }

    private function kindRank(string $kind): int
    {
        return match ($kind) {
            OperationKind::Destructive => 4,
            OperationKind::Write => 3,
            OperationKind::Read => 2,
            OperationKind::Unknown => 1,
        };
    }

    private function short(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }
}
