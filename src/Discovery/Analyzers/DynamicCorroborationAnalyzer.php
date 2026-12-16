<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use Illuminate\Support\Str;
use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\DynamicSummary;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Discovery\SoftDeleteVerdict;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\EntryPoint;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceSource;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use MohamedFayez\AiAssistant\Dynamic\Observation;
use MohamedFayez\AiAssistant\Dynamic\TraceSet;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Property;

/**
 * Matches runtime observations (recorded during the host's own tests) to an operation
 * and adds dynamic evidence (ADR 0011). Runs last, only when a TraceSet is given.
 *
 * Dynamic evidence can only add doubt: corroborations (K1-K6) and notes (N1-N2) never
 * satisfy an eligibility gate (the evaluators count static evidence only); contradictions
 * (C1, C2) are normal conflicts, and only exist relative to a STATIC claim.
 *
 * An observation counts only while it is current: the controller file, every policy file
 * it consulted and (runtime route source only) the middleware list must be unchanged.
 */
final class DynamicCorroborationAnalyzer implements Analyzer
{
    public const DEFAULT_IGNORE_WRITE_TABLES = [
        'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        'personal_access_tokens', 'telescope_entries', 'telescope_entries_tags', 'telescope_monitoring',
        'pulse_entries', 'pulse_aggregates', 'pulse_values',
    ];

    /** Max citations per evidence item. */
    private const MAX_CITATIONS = 3;

    /** @var array<string, list<Observation>> */
    private array $byRoute = [];

    /** @var array<string, string|null> */
    private array $fileHashes = [];

    /** @var list<string>|null */
    private ?array $routeHashes = null;

    /** @var array<int, true> */
    private array $matched = [];

    /** @var array<int, true> */
    private array $stale = [];

    /**
     * @param  bool  $checkMiddleware  Compare the recorded middleware list (runtime route source only).
     * @param  list<string>  $ignoreWriteTables  Framework bookkeeping tables that never count for C1/N1.
     */
    public function __construct(
        private TraceSet $traces,
        private bool $checkMiddleware = true,
        private array $ignoreWriteTables = self::DEFAULT_IGNORE_WRITE_TABLES,
    ) {
        foreach ($traces->observations() as $observation) {
            $this->byRoute[$this->key($observation->action, $observation->uri)][] = $observation;
        }
    }

    /**
     * @return array{matched: int, stale: int, unmatched: int, route_source_middleware_checked: bool}
     */
    public function counts(): array
    {
        $matched = count($this->matched);
        $stale = count(array_diff_key($this->stale, $this->matched));

        return [
            'matched' => $matched,
            'stale' => $stale,
            'unmatched' => max(0, count($this->traces->observations()) - $matched - $stale),
            'route_source_middleware_checked' => $this->checkMiddleware,
        ];
    }

    public function analyze(OperationDraft $draft, AnalysisContext $context): void
    {
        [$current, $staleCount] = $this->observationsFor($draft, $context);

        $draft->dynamic = $this->summarize($draft, $current, $staleCount);

        if ($current === []) {
            return;
        }

        $this->corroborate($draft, $current);
        $this->contradict($draft, $current);
        $this->softDelete($draft, $current, $context);
    }

    /**
     * @return array{0: list<Observation>, 1: int} Current observations and the number of stale ones.
     */
    private function observationsFor(OperationDraft $draft, AnalysisContext $context): array
    {
        /** @var array<int, array{0: Observation, 1: bool}> $seen */
        $seen = [];

        foreach ($draft->entryPoints as $entry) {
            if ($entry->type !== 'route' || $entry->uri === null) {
                continue;
            }

            $action = $entry->isClosure ? 'Closure' : $entry->handlerKey();
            if ($action === null) {
                continue;
            }

            foreach ($this->byRoute[$this->key($action, $entry->uri)] ?? [] as $observation) {
                if (array_intersect($observation->methods, $entry->httpMethods) === []) {
                    continue;
                }

                $id = spl_object_id($observation);
                $isCurrent = $this->isCurrent($observation, $entry, $context);
                $seen[$id] = [$observation, ($seen[$id][1] ?? false) || $isCurrent];
            }
        }

        $current = [];
        $staleCount = 0;
        foreach ($seen as $id => [$observation, $isCurrent]) {
            if ($isCurrent) {
                $current[] = $observation;
                $this->matched[$id] = true;
            } else {
                $staleCount++;
                $this->stale[$id] = true;
            }
        }

        return [$current, $staleCount];
    }

    private function isCurrent(Observation $o, EntryPoint $entry, AnalysisContext $context): bool
    {
        if (! $entry->isClosure) {
            $hash = $entry->controllerClass !== null ? $this->classFileHash($entry->controllerClass, $context) : null;
            if ($hash === null || $o->actionFileSha256 !== $hash) {
                return false;
            }
        } elseif ($o->actionFileSha256 !== null && ! in_array($o->actionFileSha256, $this->routeFileHashes($context), true)) {
            // A closure route: the recorded hash is that of the file defining the closure, which must
            // still be one of the route files as it is now. (Without a recorded hash it cannot be checked.)
            return false;
        }

        foreach ($o->formRequests as $request) {
            if ($this->classFileHash($request['class'], $context) !== $request['sha256']) {
                return false;
            }
        }

        foreach ($o->gates as $gate) {
            if ($gate['policy'] === null || $gate['policy_file_sha256'] === null) {
                continue;
            }
            if ($this->classFileHash($gate['policy'], $context) !== $gate['policy_file_sha256']) {
                return false;
            }
        }

        return ! $this->checkMiddleware || $o->middleware === $entry->middleware;
    }

    /**
     * @return list<string> sha256 of every PHP file under routes/.
     */
    private function routeFileHashes(AnalysisContext $context): array
    {
        if ($this->routeHashes !== null) {
            return $this->routeHashes;
        }

        $hashes = [];
        $dir = rtrim($context->basePath, '/').'/routes';
        if (is_dir($dir)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                    $hash = hash_file('sha256', $file->getPathname());
                    if ($hash !== false) {
                        $hashes[] = $hash;
                    }
                }
            }
        }

        return $this->routeHashes = $hashes;
    }

    private function classFileHash(string $class, AnalysisContext $context): ?string
    {
        if (array_key_exists($class, $this->fileHashes)) {
            return $this->fileHashes[$class];
        }

        $parsed = $context->index->find($class);
        $hash = null;
        if ($parsed !== null) {
            // ParsedClass::$file is relative to the analyzed base path.
            $path = str_starts_with($parsed->file, '/') ? $parsed->file : rtrim($context->basePath, '/').'/'.$parsed->file;
            $hash = is_file($path) ? (hash_file('sha256', $path) ?: null) : null;
        }

        return $this->fileHashes[$class] = $hash;
    }

    /**
     * @param  list<Observation>  $current
     */
    private function summarize(OperationDraft $draft, array $current, int $staleCount): DynamicSummary
    {
        $summary = new DynamicSummary(0, $staleCount);
        $tests = [];
        $fakes = [];
        $tables = [];

        foreach ($current as $o) {
            $summary->observations++;
            $summary->clean += $o->middlewareAltered ? 0 : 1;
            $tests[$this->testLabel($o)] = true;

            $code = $o->status === null ? 'none' : $o->status;
            $summary->statuses[$code] = ($summary->statuses[$code] ?? 0) + 1;
            $summary->actors[$o->actor['authenticated'] ? 'authenticated' : 'guest']++;

            foreach ($o->gates as $gate) {
                $key = $gate['ability'].'|'.($gate['policy'] ?? '');
                $summary->gates[$key] ??= ['ability' => $gate['ability'], 'policy' => $gate['policy'], 'allowed' => 0, 'denied' => 0];
                $summary->gates[$key][$gate['allowed'] ? 'allowed' : 'denied']++;
            }

            foreach (['select', 'insert', 'update', 'delete', 'other'] as $verb) {
                $summary->queries[$verb] += $o->queries[$verb];
            }
            foreach ($o->queries['tables'] as $table) {
                $tables[$table] = true;
            }
            foreach (['events', 'jobs', 'mail', 'notifications'] as $kind) {
                $summary->sideEffects[$kind] = array_merge($summary->sideEffects[$kind], $o->sideEffects[$kind]);
            }
            foreach ($o->fakes as $fake) {
                $fakes[$fake] = true;
            }
        }

        $summary->tests = $this->sorted(array_keys($tests));
        ksort($summary->statuses);
        ksort($summary->gates);
        $summary->queries['tables'] = $this->sorted(array_keys($tables));
        foreach ($summary->sideEffects as $kind => $list) {
            $summary->sideEffects[$kind] = $this->sorted($list);
        }
        $summary->fakes = $this->sorted(array_keys($fakes));

        return $summary;
    }

    /**
     * K1-K6 and N1-N2: corroborations and notes. None of them affects eligibility.
     *
     * @param  list<Observation>  $current
     */
    private function corroborate(OperationDraft $draft, array $current): void
    {
        $summary = $draft->dynamic;
        if ($summary === null) {
            return;
        }

        $clean = array_values(array_filter($current, static fn (Observation $o): bool => ! $o->middlewareAltered));

        // K1: exercised (unclean observations count too).
        $codes = [];
        foreach ($summary->statuses as $code => $n) {
            $codes[] = ($code === 'none' ? 'no status' : $code).'×'.$n;
        }
        $this->add($draft, 'K1', EvidenceCategory::Test, EvidenceStrength::StrongInference,
            'Observed at runtime: '.count($current).' request(s) from '.count($summary->tests).' test(s) reached this route ('.implode(', ', $codes).').',
            $current);

        // K2: a non-owner was denied.
        $denied = [];
        $by = [];
        foreach ($clean as $o) {
            if (! $o->actor['authenticated'] || ! in_array($o->status, [403, 404], true)) {
                continue;
            }
            foreach ($o->bound as $b) {
                if ($b['owned_by_actor'] === false) {
                    $denied[] = $o;
                    foreach ($o->gates as $gate) {
                        if ($gate['on_bound'] === $b['param'] && ! $gate['allowed'] && $gate['policy'] !== null) {
                            $by[$this->short($gate['policy']).'::'.$gate['ability']] = true;
                        }
                    }
                    break;
                }
            }
        }
        if ($denied !== []) {
            $statuses = $this->sorted(array_unique(array_map(static fn (Observation $o): string => (string) $o->status, $denied)));
            $this->add($draft, 'K2', EvidenceCategory::Ownership, EvidenceStrength::StrongInference,
                'Runtime: a non-owner request was denied ('.implode('/', $statuses).')'.($by !== [] ? ' [by '.implode(', ', $this->sorted(array_keys($by))).']' : '').'.',
                $denied);
        }

        // K3: an authorization check on a route-bound model was evaluated.
        /** @var array<string, array{label: string, allowed: int, denied: int, obs: list<Observation>}> $checks */
        $checks = [];
        foreach ($clean as $o) {
            foreach ($o->gates as $gate) {
                if ($gate['on_bound'] === null) {
                    continue;
                }
                $on = implode(', ', array_map(fn (string $c): string => $this->short($c), $gate['args']));
                $key = $gate['ability']."\0".$on;
                $checks[$key] ??= ['label' => "ability '".$gate['ability']."' evaluated".($on !== '' ? ' on '.$on : ''), 'allowed' => 0, 'denied' => 0, 'obs' => []];
                $checks[$key][$gate['allowed'] ? 'allowed' : 'denied']++;
                $checks[$key]['obs'][] = $o;
            }
        }
        ksort($checks);
        foreach ($checks as $check) {
            $this->add($draft, 'K3', EvidenceCategory::Authorization, EvidenceStrength::StrongInference,
                'Runtime: '.$check['label'].' (allowed '.$check['allowed'].', denied '.$check['denied'].').', $check['obs']);
        }

        // K4: a read that never wrote.
        if ($draft->kind === OperationKind::Read) {
            $qualifying = array_values(array_filter(
                $clean,
                fn (Observation $o): bool => $this->isSuccess($o) && ! in_array('EventFake', $o->fakes, true),
            ));
            // TRUNCATE / CALL / DDL ("other") may write: not a clean read.
            $noWrites = $qualifying !== [];
            foreach ($qualifying as $o) {
                if ($this->countedWrites($o) !== [] || $o->queries['other'] > 0) {
                    $noWrites = false;
                }
            }
            if ($noWrites) {
                $this->add($draft, 'K4', EvidenceCategory::ReadWrite, EvidenceStrength::StrongInference,
                    'Runtime: no database writes in '.count($qualifying).' successful request(s).', $qualifying);
            }
        }

        // K5: side effects observed.
        $effects = ['events' => [], 'jobs' => [], 'mail' => [], 'notifications' => []];
        $withEffects = [];
        foreach ($clean as $o) {
            foreach ($effects as $kind => $list) {
                if ($o->sideEffects[$kind] !== []) {
                    $effects[$kind] = array_merge($effects[$kind], $o->sideEffects[$kind]);
                    $withEffects[spl_object_id($o)] = $o;
                }
            }
        }
        if ($withEffects !== []) {
            $parts = [];
            foreach ($effects as $kind => $list) {
                if ($list !== []) {
                    $parts[] = $kind.' ['.implode(', ', array_map(fn (string $c): string => $this->short($c), $this->sorted($list))).']';
                }
            }
            $this->add($draft, 'K5', EvidenceCategory::SideEffect, EvidenceStrength::StrongInference,
                'Observed at runtime: '.implode(', ', $parts).'.', array_values($withEffects));
        }

        // K6: a SELECT bound to the caller's id.
        $bound = [];
        foreach ($clean as $o) {
            if (! $this->isSuccess($o)) {
                continue;
            }
            foreach ($o->queries['actor_bound_tables'] as $table) {
                $bound[$table][] = $o;
            }
        }
        ksort($bound);
        foreach ($bound as $table => $observations) {
            $this->add($draft, 'K6', EvidenceCategory::Ownership, EvidenceStrength::WeakInference,
                'Runtime: a SELECT on '.$table.' was bound to the caller\'s id.', $observations);
        }

        // N1: a write outside the action (middleware, binding, listener): a note, never a conflict.
        $outside = [];
        foreach ($clean as $o) {
            foreach ($o->queries['writes'] as $w) {
                if ($w['in_action'] !== true && ! $this->ignored($w['table'])) {
                    $outside[$w['table'].' ('.$w['verb'].')'.($w['in_action'] === null ? ' [closure route]' : '')][] = $o;
                }
            }
        }
        ksort($outside);
        foreach ($outside as $label => $observations) {
            $this->add($draft, 'N1', EvidenceCategory::ReadWrite, EvidenceStrength::WeakInference,
                'Runtime: a write to '.$label.' happened outside the action (middleware, route binding or a listener) — noted, not a conflict.', $observations);
        }

        // N2: a non-owner allowed by an authorization check.
        $allowed = [];
        foreach ($clean as $o) {
            if (! $this->isSuccess($o)) {
                continue;
            }
            foreach ($o->bound as $b) {
                if ($b['owned_by_actor'] !== false) {
                    continue;
                }
                foreach ($o->gates as $gate) {
                    if ($gate['on_bound'] === $b['param'] && $gate['allowed']) {
                        $who = $gate['policy'] !== null ? $this->short($gate['policy']).'::'.$gate['ability'] : "ability '".$gate['ability']."'";
                        $allowed[$who][] = $o;
                    }
                }
            }
        }
        ksort($allowed);
        foreach ($allowed as $who => $observations) {
            $this->add($draft, 'N2', EvidenceCategory::Ownership, EvidenceStrength::WeakInference,
                'Runtime: a non-owner was allowed by '.$who.' (e.g. an admin rule) — host authorization decided.', $observations);
        }
    }

    /**
     * C1 and C2: contradictions, only against a static claim.
     *
     * @param  list<Observation>  $current
     */
    private function contradict(OperationDraft $draft, array $current): void
    {
        $summary = $draft->dynamic;
        if ($summary === null) {
            return;
        }

        $clean = array_values(array_filter($current, static fn (Observation $o): bool => ! $o->middlewareAltered));

        // C1: a write inside the action of an operation classified as a read.
        if ($draft->kind === OperationKind::Read) {
            $writes = [];
            foreach ($clean as $o) {
                if (! $this->isSuccess($o) || in_array('EventFake', $o->fakes, true)) {
                    continue;
                }
                foreach ($o->queries['writes'] as $w) {
                    if ($w['in_action'] === true && ! $this->ignored($w['table'])) {
                        $writes[$w['table'].' ('.$w['verb'].')'][] = $o;
                    }
                }
            }
            ksort($writes);
            foreach ($writes as $label => $observations) {
                $this->add($draft, 'C1', EvidenceCategory::ReadWrite, EvidenceStrength::Conflict,
                    'Runtime: this operation is classified as a read, but a successful request wrote to '.$label.' inside the action.', $observations);
            }
        }

        // C2: a non-owner received 2xx without any authorization check on the bound model.
        $unchecked = [];
        foreach ($clean as $o) {
            if (! $this->isSuccess($o) || ! $o->actor['authenticated']) {
                continue;
            }
            foreach ($o->bound as $b) {
                if ($b['owned_by_actor'] !== false) {
                    continue;
                }
                $checked = false;
                foreach ($o->gates as $gate) {
                    // A denied check followed by a 2xx did not protect the model: only an allowed check counts.
                    if ($gate['on_bound'] === $b['param'] && $gate['allowed']) {
                        $checked = true;
                    }
                }
                if (! $checked) {
                    $unchecked[$this->short($b['model'])." '".$b['param']."'"][] = $o;
                }
            }
        }
        if ($unchecked === []) {
            return;
        }

        ksort($unchecked);
        $claim = $this->hasStaticOwnershipClaim($draft);

        foreach ($unchecked as $what => $observations) {
            if ($claim) {
                $this->add($draft, 'C2', EvidenceCategory::Ownership, EvidenceStrength::Conflict,
                    'Runtime: a non-owner received a successful response for '.$what.' without any authorization check on it — contradicts the static ownership evidence.', $observations);

                continue;
            }

            $this->add($draft, 'C2', EvidenceCategory::Ownership, EvidenceStrength::WeakInference,
                'Runtime: a non-owner received a successful response for '.$what.' without any authorization check on it — no static ownership claim to contradict, but a forced read is refused.', $observations, false);

            if (! $summary->hasFlag(DynamicSummary::FLAG_CROSS_OWNER_UNCHECKED)) {
                $summary->flags[] = DynamicSummary::FLAG_CROSS_OWNER_UNCHECKED;
                $at = $this->citations($observations)[0] ?? null;
                if ($at !== null) {
                    $summary->flagSources[DynamicSummary::FLAG_CROSS_OWNER_UNCHECKED] = $at->file.':'.$at->lineStart;
                }
            }
        }
    }

    /**
     * C3 and K7 (ADR 0015 §1), only against a static `soft` verdict.
     *
     * C3: a SQL DELETE observed for the route contradicts the static soft-delete proof. The verdict becomes
     * `contradicted` and a Conflict is added, so the operation is refused twice (gate and has_conflict).
     * K7 (a note, never a grant): an UPDATE on the model's table and no DELETE.
     *
     * @param  list<Observation>  $current
     */
    private function softDelete(OperationDraft $draft, array $current, AnalysisContext $context): void
    {
        $verdict = $draft->softDelete;

        if ($draft->kind !== OperationKind::Destructive || $verdict === null || $verdict->verdict !== SoftDeleteVerdict::SOFT) {
            return;
        }

        $deletes = [];
        $all = [];
        foreach ($current as $o) {
            foreach ($this->countedDeletes($o) as $table) {
                $deletes[$table][$this->testLabel($o)] = $o;
                $all[] = $o;
            }
        }

        if ($deletes !== []) {
            ksort($deletes);
            foreach ($deletes as $table => $observations) {
                ksort($observations);
                $first = (string) array_key_first($observations);
                $this->add($draft, 'C3', EvidenceCategory::ReadWrite, EvidenceStrength::Conflict,
                    'Runtime: a SQL DELETE on '.$table.' was observed for this route in '.$first.' — contradicts the static soft-delete proof.',
                    array_values($observations));
            }

            $draft->softDelete = $verdict->contradicted(array_map(
                static fn (Citation $c): string => $c->file.':'.$c->lineStart,
                $this->citations($all),
            ));

            return;
        }

        $table = $verdict->model !== null ? $this->tableOf($verdict->model, $context) : null;
        $updated = [];
        foreach ($current as $o) {
            foreach ($o->queries['writes'] as $w) {
                if ($table !== null && $w['verb'] === 'update' && $w['table'] === $table) {
                    $updated[] = $o;
                }
            }
        }

        if ($updated !== []) {
            $this->add($draft, 'K7', EvidenceCategory::ReadWrite, EvidenceStrength::WeakInference,
                'Runtime: soft delete observed (UPDATE on '.$table.', no DELETE).', $updated);
        }
    }

    /**
     * Tables a SQL DELETE hit, minus the ignored ones. A delete count that the (capped) writes list does not
     * explain counts as real, so it is reported as "unknown".
     *
     * @return list<string>
     */
    private function countedDeletes(Observation $o): array
    {
        $total = $o->queries['delete'];

        if ($total === 0) {
            return [];
        }

        $listed = [];
        $real = [];
        foreach ($o->queries['writes'] as $w) {
            if ($w['verb'] === 'delete') {
                $listed[] = $w['table'];

                if (! $this->ignored($w['table'])) {
                    $real[$w['table']] = $w['table'];
                }
            }
        }

        if (count($listed) < $total) {
            $real['unknown'] = 'unknown';
        }

        return array_values($real);
    }

    /**
     * The model's table: a literal `$table` property in the indexed model, else Laravel's convention.
     */
    private function tableOf(string $model, AnalysisContext $context): string
    {
        $parsed = $context->index->resolve($model);

        foreach ($parsed !== null ? $parsed->node->stmts : [] as $stmt) {
            if ($stmt instanceof Property) {
                foreach ($stmt->props as $prop) {
                    if ($prop->name->toString() === 'table' && $prop->default instanceof String_) {
                        return $prop->default->value;
                    }
                }
            }
        }

        return Str::snake(Str::pluralStudly($this->short($model)));
    }

    private function hasStaticOwnershipClaim(OperationDraft $draft): bool
    {
        foreach ($draft->evidenceInCategory(EvidenceCategory::Ownership) as $e) {
            if (! $e->isDynamic() && in_array($e->strength, [EvidenceStrength::VerifiedFact, EvidenceStrength::StrongInference], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Observation>  $observations
     */
    private function add(OperationDraft $draft, string $rule, string $category, string $strength, string $statement, array $observations, bool $record = true): void
    {
        $citations = $this->citations($observations);
        if ($citations === []) {
            return;
        }

        $draft->addEvidence(new Evidence($category, $strength, $statement, $citations, EvidenceSource::Dynamic));

        $summary = $draft->dynamic;
        if ($summary === null || ! $record) {
            return;
        }

        if ($strength === EvidenceStrength::Conflict) {
            $summary->contradictedBy = $this->sorted(array_merge($summary->contradictedBy, [$rule]));
        } elseif (str_starts_with($rule, 'K')) {
            $summary->corroboratedBy = $this->sorted(array_merge($summary->corroboratedBy, [$rule]));
        }
    }

    /**
     * @param  list<Observation>  $observations
     * @return list<Citation>
     */
    private function citations(array $observations): array
    {
        $unique = [];
        foreach ($observations as $o) {
            $unique[$o->test['file'].':'.str_pad((string) $o->test['line'], 8, '0', STR_PAD_LEFT).':'.$o->test['class'].'::'.$o->test['method']] = new Citation(
                file: $o->test['file'],
                class: $o->test['class'],
                method: $o->test['method'],
                lineStart: $o->test['line'],
            );
        }
        ksort($unique);

        return array_slice(array_values($unique), 0, self::MAX_CITATIONS);
    }

    /**
     * Writes not accounted for by ignored tables. Counts are authoritative: a write count
     * the (capped) writes list does not explain is treated as a real write.
     *
     * @return list<string>
     */
    private function countedWrites(Observation $o): array
    {
        $total = $o->queries['insert'] + $o->queries['update'] + $o->queries['delete'];
        if ($total === 0) {
            return [];
        }

        $real = [];
        foreach ($o->queries['writes'] as $w) {
            if (! $this->ignored($w['table'])) {
                $real[] = $w['table'];
            }
        }

        return count($o->queries['writes']) < $total && $real === [] ? ['unknown'] : $real;
    }

    private function ignored(string $table): bool
    {
        return in_array($table, $this->ignoreWriteTables, true);
    }

    private function isSuccess(Observation $o): bool
    {
        return $o->status !== null && $o->status >= 200 && $o->status < 300;
    }

    private function testLabel(Observation $o): string
    {
        return $o->test['class'].'::'.$o->test['method'];
    }

    private function key(string $action, string $uri): string
    {
        return $action.'|'.trim($uri, '/');
    }

    private function short(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $out = array_values(array_unique(array_map('strval', $values)));
        sort($out, SORT_STRING);

        return $out;
    }
}
