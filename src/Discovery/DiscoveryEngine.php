<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Contracts\RouteProvider;
use MohamedFayez\AiAssistant\Analysis\RuntimeRouteProvider;
use MohamedFayez\AiAssistant\Discovery\Analyzers\ControllerBodyAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Analyzers\DynamicCorroborationAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Analyzers\FormRequestAuthorizationAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Analyzers\MiddlewareAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Analyzers\OwnershipSourcesAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Analyzers\ParameterAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Analyzers\ReadWriteClassifier;
use MohamedFayez\AiAssistant\Discovery\Analyzers\SoftDeleteAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Analyzers\TestCoverageAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use MohamedFayez\AiAssistant\Dynamic\TraceSet;
use MohamedFayez\AiAssistant\Support\PackageVersion;

/**
 * Orchestrates discovery: cluster routes into candidate operations, enrich each
 * with deterministic analyzers, merge operations that provably delegate to the
 * same service method, then score completeness and eligibility.
 */
final class DiscoveryEngine
{
    /** Version of the JSON report contract (meta.schema_version). */
    public const SCHEMA_VERSION = '1.2';

    /** @var list<Analyzer> */
    private array $analyzers;

    private CompletenessEvaluator $completenessEvaluator;

    private EligibilityEvaluator $eligibilityEvaluator;

    private ?DynamicCorroborationAnalyzer $dynamicAnalyzer = null;

    /**
     * @var list<Analyzer> The analyzers in execution order: `$analyzers` plus the soft-delete analysis (not counted in meta.analyzer_count).
     */
    private array $pipeline = [];

    /**
     * @param  list<Analyzer>|null  $analyzers
     * @param  TraceSet|null  $traces  Runtime observations (ADR 0011); null = purely static analysis.
     * @param  list<string>|null  $ignoreWriteTables  Tables whose writes never count for runtime contradictions (config dynamic.ignore_write_tables).
     */
    public function __construct(
        private RouteProvider $routeProvider,
        private CodebaseIndex $index,
        private string $basePath,
        ?array $analyzers = null,
        private bool $ignoreVendor = true,
        ?CompletenessEvaluator $completenessEvaluator = null,
        ?EligibilityEvaluator $eligibilityEvaluator = null,
        private ?AdapterConfig $adapters = null,
        private ?TraceSet $traces = null,
        ?array $ignoreWriteTables = null,
    ) {
        $this->adapters ??= new AdapterConfig;
        $this->completenessEvaluator = $completenessEvaluator ?? new CompletenessEvaluator;
        $this->eligibilityEvaluator = $eligibilityEvaluator ?? new EligibilityEvaluator;
        $this->analyzers = $analyzers ?? [
            new ParameterAnalyzer,
            new MiddlewareAnalyzer,
            new ControllerBodyAnalyzer,
            new FormRequestAuthorizationAnalyzer, // after ControllerBodyAnalyzer: reconciles its ownership/IDOR verdict
            new OwnershipSourcesAnalyzer, // after the authorization analyzers: policies, global scopes and route binding
            new ReadWriteClassifier,
            new TestCoverageAnalyzer,
        ];

        if ($traces !== null) {
            // Last: it reads the static evidence the other analyzers produced. The middleware list is only
            // comparable with the live route table.
            $this->dynamicAnalyzer = new DynamicCorroborationAnalyzer(
                $traces,
                $routeProvider instanceof RuntimeRouteProvider,
                $ignoreWriteTables ?? DynamicCorroborationAnalyzer::DEFAULT_IGNORE_WRITE_TABLES,
            );
            $this->analyzers[] = $this->dynamicAnalyzer;
        }

        // The soft-delete verdict (ADR 0015) needs the kind and the delete sites, and the dynamic rule C3 needs the verdict:
        // it runs just before the dynamic analyzer, or last. It is a pass of the engine, not a counted analyzer, so
        // meta.analyzer_count stays what it was in 1.6.
        $softDelete = new SoftDeleteAnalyzer;
        $this->pipeline = [];
        $placed = false;
        foreach ($this->analyzers as $analyzer) {
            if ($analyzer === $this->dynamicAnalyzer) {
                $this->pipeline[] = $softDelete;
                $placed = true;
            }
            $this->pipeline[] = $analyzer;
        }
        if (! $placed) {
            $this->pipeline[] = $softDelete;
        }
    }

    public function discover(): DiscoveryResult
    {
        Adapters::activate($this->adapters ?? new AdapterConfig, $this->index);

        try {
            return $this->run();
        } finally {
            Adapters::deactivate();
        }
    }

    private function run(): DiscoveryResult
    {
        $routes = $this->routeProvider->routes();

        $clusterer = new OperationClusterer($this->index, $this->ignoreVendor);
        $drafts = $clusterer->cluster($routes);

        $context = new AnalysisContext($this->index, $this->basePath, $routes, $this->adapters);

        foreach ($drafts as $draft) {
            foreach ($this->pipeline as $analyzer) {
                try {
                    $analyzer->analyze($draft, $context);
                } catch (\Throwable $e) {
                    // One failing step must not abort discovery (nor credit anything): say so and carry on.
                    $note = 'Analysis step '.(new \ReflectionClass($analyzer))->getShortName().' failed: '.get_class($e).': '.$e->getMessage().' — evidence for this operation may be incomplete.';
                    $draft->addEvidence(Evidence::unknown(EvidenceCategory::Grouping, $note));
                    $draft->addEvidence(Evidence::unknown(EvidenceCategory::Ownership, $note)); // keeps it from reading as eligible
                }
            }
        }

        $drafts = $this->mergeByServiceMethod($drafts);
        $this->noteRelatedOperations($drafts);

        $operations = [];
        /** @var array<string, float> $sortScores Completeness without dynamic evidence: runtime traces never reorder the report. */
        $sortScores = [];
        foreach ($drafts as $draft) {
            $completeness = $this->completenessEvaluator->evaluate($draft);
            $sortScores[$draft->slug] = $draft->dynamic === null ? $completeness->score() : $this->completenessEvaluator->evaluate($this->withoutDynamic($draft))->score();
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
                dynamic: $draft->dynamic?->toArray(),
                softDelete: $draft->kind === OperationKind::Destructive ? ($draft->softDelete ?? $this->unprovable('the soft-delete analysis did not complete for this operation'))->toArray() : null,
            );
        }

        $operations = $this->sortForReview($operations, $sortScores);

        $meta = [
            'generated_at' => date(DATE_ATOM),
            'base_path' => $this->basePath,
            'total_routes' => count($routes),
            'analyzed_operations' => count($operations),
            'analyzer_count' => count($this->analyzers),
            'llm_used' => false,
            'package_version' => PackageVersion::get(),
            'schema_version' => self::SCHEMA_VERSION,
        ];

        if ($this->traces !== null && $this->dynamicAnalyzer !== null) {
            $meta['dynamic'] = $this->dynamicMeta($this->traces, $this->dynamicAnalyzer);
        }

        return new DiscoveryResult(
            operations: $operations,
            skippedRoutes: $clusterer->skipped(),
            meta: $meta,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function dynamicMeta(TraceSet $traces, DynamicCorroborationAnalyzer $analyzer): array
    {
        $counts = $traces->counts();

        return [
            'trace_path' => $traces->path(),
            'files' => $counts['files'],
            'accepted_files' => $counts['accepted_files'],
            'rejected_files' => $traces->rejectedFiles(),
            'trace_files' => array_map(static fn (array $f): array => ['file' => $f['name'], 'sha256' => $f['sha256']], $traces->files()),
            'records' => $counts['records'],
            'observations' => $counts['observations'],
        ] + $analyzer->counts() + ['traces_sha256' => $traces->tracesSha256()];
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
            $primary->writesDataConfirmed = $primary->writesDataConfirmed || $other->writesDataConfirmed;
            $primary->hasDestructiveWrite = $primary->hasDestructiveWrite || $other->hasDestructiveWrite;

            if ($other->dynamic !== null) {
                $primary->dynamic = $primary->dynamic !== null ? $primary->dynamic->merge($other->dynamic) : $other->dynamic;
            }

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
        (new MiddlewareAnalyzer)->detectAuthConflict($primary, $this->index);

        // A merged conflict makes the per-draft "Authenticated, but ..." IDOR wording untrue.
        if ($this->hasAuthConflict($primary)) {
            foreach ($primary->evidence as $i => $e) {
                if ($e->category === EvidenceCategory::Ownership && $e->isUnknown() && $e->statement === ControllerBodyAnalyzer::IDOR_WORDING) {
                    $primary->evidence[$i] = Evidence::unknown(EvidenceCategory::Ownership, ControllerBodyAnalyzer::CONFLICT_WORDING);
                }
            }
        }

        $primary->addEvidence(Evidence::strong(
            EvidenceCategory::Grouping,
            'Merged '.count($group).' operations that delegate to the same service method '.$serviceMethod.': '.implode(', ', $mergedSlugs).'.',
            [new Citation(file: 'service', method: $serviceMethod)],
        ));
        $primary->addGroupingNote('Merged on shared service method '.$serviceMethod.' (strong inference).');

        // One verdict cannot vouch for several routes: a merged destructive operation is not provable.
        if ($primary->kind === OperationKind::Destructive) {
            $primary->softDelete = $this->unprovable('the operation merges several routes (not provable)');
        }

        return $primary;
    }

    private function unprovable(string $reason): SoftDeleteVerdict
    {
        return new SoftDeleteVerdict(SoftDeleteVerdict::UNKNOWN, reasons: [$reason]);
    }

    private function withoutDynamic(OperationDraft $draft): OperationDraft
    {
        $copy = clone $draft;
        $copy->evidence = array_values(array_filter($draft->evidence, static fn (Evidence $e): bool => ! $e->isDynamic()));

        return $copy;
    }

    private function hasAuthConflict(OperationDraft $draft): bool
    {
        foreach ($draft->evidenceInCategory(EvidenceCategory::Authentication) as $e) {
            if ($e->isConflict()) {
                return true;
            }
        }

        return false;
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
            $key = $item->source.'|'.$item->category.'|'.$item->strength.'|'.$item->statement;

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
     * @param  array<string, float>  $scores  Static completeness score per slug.
     * @return list<BusinessOperation>
     */
    private function sortForReview(array $operations, array $scores): array
    {
        $key = fn (BusinessOperation $op): array => [
            $op->hasConflict() ? 0 : 1,          // conflicts first
            -$this->kindRank($op->kind),         // writes/destructive before reads
            $scores[$op->slug] ?? $op->completeness->score(), // lower completeness first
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
            default => 1,
        };
    }

    private function short(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }
}
