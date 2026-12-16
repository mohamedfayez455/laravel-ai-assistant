<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use Illuminate\Routing\Router;
use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Confirmation\DestructiveConfig;
use MohamedFayez\AiAssistant\Confirmation\DestructiveSuspensions;
use MohamedFayez\AiAssistant\Contracts\Review\OverrideRepository;
use MohamedFayez\AiAssistant\Contracts\Review\VersionRepository;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Support\AtomicFile;
use MohamedFayez\AiAssistant\Support\FileLock;
use MohamedFayez\AiAssistant\Support\OutputDirectory;
use MohamedFayez\AiAssistant\Tools\ManifestPublisher;
use MohamedFayez\AiAssistant\Tools\OperationBinder;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * The review API (also behind `ai:review` and `ai:publish-tools`). It holds
 * only collaborators, never request state, and is bound non-shared. Every
 * mutation runs under the review lock and is journalled BEFORE it changes
 * anything. The mutating methods write files in the application base path:
 * meant for development and CI, a host that exposes them must gate them itself.
 */
final class ReviewManager
{
    /**
     * @param  array<string, mixed>  $toolsConfig  The `ai-assistant.tools` config.
     * @param  bool  $auditEnabled  `ai-assistant.audit.enabled`. Destructive tools need it (fail closed: default false).
     * @param  array<string, mixed>  $destructiveConfig  The `ai-assistant.destructive` config.
     * @param  ?\Closure(string): bool  $abilityDefined  Does the Gate know this ability? (display only: the runtime checks it again.)
     * @param  ?DestructiveSuspensions  $suspensions  The runtime suspension markers (ADR 0015 §5): read by list and rollback, cleared by a new sign-off.
     */
    public function __construct(
        private OverrideRepository $overrides,
        private VersionRepository $versions,
        private ReviewJournal $journal,
        private AuditLogger $audit,
        private FileLock $lock,
        private Router $router,
        private array $toolsConfig,
        private string $manifestPath,
        private string $reportPath,
        private ?string $key,
        private string $packageVersion,
        private string $basePath,
        private bool $auditEnabled = false,
        private array $destructiveConfig = [],
        private ?\Closure $abilityDefined = null,
        private ?DestructiveSuspensions $suspensions = null,
    ) {}

    /**
     * A copy that reads another discovery report by default.
     */
    public function withReport(string $reportPath): self
    {
        $copy = clone $this;
        $copy->reportPath = $reportPath;

        return $copy;
    }

    // ------------------------------------------------------------------ read

    /**
     * Exception-first: items needing attention, or everything with $all / a status filter.
     *
     * @param  list<string>  $statuses  published|skipped|forced|overridden|stale|orphaned|candidate
     * @return list<ReviewItem>
     *
     * @throws ReviewRefused|InvalidOverrides
     */
    public function items(array $statuses = [], bool $all = false): array
    {
        [$manifest, $set, $report] = $this->compile(null);
        $current = $this->loadCurrent($this->manifestPath);
        $binder = new OperationBinder($this->router);
        $writeBinder = $binder;
        $merger = new OverrideMerger(new OperationFingerprint, new EvidenceDigest);
        $fingerprints = new OperationFingerprint;

        $pending = [];
        foreach ($manifest->tools as $tool) {
            $pending[$tool->slug] = $tool;
        }
        $skipped = [];
        foreach ($manifest->skipped as $s) {
            $skipped[$s['slug']] = $s['reason'];
        }
        $published = [];
        foreach ($current !== null ? $current->tools : [] as $tool) {
            $published[$tool->slug] = true;
        }

        $items = [];
        $seen = [];
        $gate = new WriteGate;
        $destructiveGate = new DestructiveGate;
        $writesWanted = $this->allowWrites() || in_array('write', $statuses, true);
        $destructiveWanted = ($this->allowWrites() && $this->allowDestructive()) || in_array('destructive', $statuses, true);

        foreach ($this->operations($report) as $slug => $op) {
            $seen[$slug] = true;
            $ov = $set->get($slug);
            $status = 'none';
            $detail = null;
            $diff = [];
            $dropped = [];
            $signedWrite = $ov !== null && $ov->writeSignoff() !== null && ($op['kind'] ?? null) === 'write';
            $signedDestructive = $ov !== null && $ov->destructiveSignoff() !== null && ($op['kind'] ?? null) === 'destructive';

            if ($ov !== null && ! $ov->isEmpty()) {
                [$bound, $why] = $signedWrite ? $writeBinder->bindWrite($op) : ($signedDestructive ? $binder->bindDestructive($op) : $binder->bind($op));
                [$status, $detail] = $signedWrite ? $merger->writeStatus($op, $bound, $why, $ov) : ($signedDestructive ? $merger->destructiveStatus($op, $bound, $why, $ov) : $merger->status($op, $bound, $why, $ov));

                if ($ov->fingerprint() !== null && $bound !== null) {
                    $current_fp = $fingerprints->of($bound);
                    $diff = $fingerprints->diff($ov->fingerprint(), $current_fp);
                    $names = array_merge(array_column($current_fp['path_params'], 'name'), array_column($current_fp['query_params'], 'name'), array_column($current_fp['body_params'] ?? [], 'name'));
                    $dropped = array_values(array_diff(array_keys($ov->parameters()), $names));
                }
            } else {
                $ov = null;
            }

            $tool = $pending[$slug] ?? null;
            $write = [];

            if (($op['kind'] ?? null) === 'write' && ($writesWanted || $signedWrite)) {
                $refusal = $gate->refusal($op);
                $write = [
                    'state' => $signedWrite ? 'signed_off' : ($refusal === null ? 'candidate' : 'ineligible'),
                    'refusal' => $refusal,
                    'tests' => $gate->testsSatisfied($op),
                    'reasons' => array_values(array_map('strval', array_filter((array) ($op['eligibility']['write_reasons'] ?? []), 'is_scalar'))),
                    'binding' => $signedWrite || $refusal === null ? $this->writeBindingSummary($writeBinder, $op) : null,
                ];
            }

            $destructive = [];

            if (($op['kind'] ?? null) === 'destructive' && ($destructiveWanted || $signedDestructive)) {
                $destructive = $this->destructiveSummary($op, $signedDestructive, $destructiveGate, $binder);
            }

            $items[] = new ReviewItem(
                $slug,
                is_string($op['kind'] ?? null) ? $op['kind'] : null,
                ($op['eligibility']['read_ok'] ?? false) === true,
                ($op['has_conflict'] ?? false) === true,
                $tool !== null ? $tool->name : null,
                isset($published[$slug]),
                $skipped[$slug] ?? null,
                $status,
                $detail,
                $tool !== null && $tool->isForced(),
                $ov,
                $tool,
                $diff,
                $dropped,
                $this->findingsFor($manifest, $slug),
                array_values(array_map('strval', (array) ($op['eligibility']['read_reasons'] ?? []))),
                $this->evidenceSummary($op),
                $write,
                $destructive,
            );
        }

        foreach ($set->all() as $slug => $ov) {
            if (! isset($seen[$slug])) {
                $items[] = new ReviewItem($slug, null, false, false, null, false, null, 'orphaned', null, false, $ov, null, [], [], $this->findingsFor($manifest, $slug));
            }
        }

        if ($statuses !== []) {
            $items = array_values(array_filter($items, static fn (ReviewItem $i): bool => $i->matches($statuses)));
        } elseif (! $all) {
            $items = array_values(array_filter($items, static fn (ReviewItem $i): bool => $i->rank() < 4));
        }

        usort($items, static fn (ReviewItem $a, ReviewItem $b): int => [$a->rank(), $a->slug] <=> [$b->rank(), $b->slug]);

        return $items;
    }

    /**
     * @throws ReviewRefused|InvalidOverrides
     */
    public function item(string $slug): ReviewItem
    {
        foreach ($this->items([], true) as $item) {
            if ($item->slug === $slug) {
                return $item;
            }
        }

        throw new ReviewRefused('Unknown operation "'.$slug.'".');
    }

    /**
     * @return list<ManifestVersion>
     */
    public function versions(): array
    {
        return $this->versions->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(?string $slug = null, int $limit = 50): array
    {
        return $this->journal->read($slug, $limit);
    }

    /**
     * null, null = previous version -> current manifest.
     *
     * @throws ReviewRefused
     */
    public function diff(?int $from = null, ?int $to = null): ManifestDiff
    {
        if ($to === null) {
            $current = $this->loadCurrent($this->manifestPath);
            if ($current === null) {
                throw new ReviewRefused('There is no valid published manifest to diff.');
            }
            $toManifest = $current;
            $toNumber = $this->versions->findByHash($current->manifestHash)?->number;
        } else {
            $toManifest = $this->loadVersion($to);
            $toNumber = $to;
        }

        if ($from === null) {
            $previous = null;
            foreach ($this->versions->all() as $version) {
                if ($toNumber === null || $version->number < $toNumber) {
                    $previous = $version->number;
                }
            }

            return ManifestDiff::between($previous !== null ? $this->loadVersion($previous) : null, $toManifest);
        }

        return ManifestDiff::between($this->loadVersion($from), $toManifest);
    }

    /**
     * The current manifest against what a publish would produce now.
     *
     * @throws ReviewRefused|InvalidOverrides
     */
    public function pendingDiff(): ManifestDiff
    {
        [$manifest] = $this->compile(null);

        return ManifestDiff::between($this->loadCurrent($this->manifestPath), $manifest);
    }

    // --------------------------------------------------------------- publish

    /**
     * @param  ?string  $manifestPath  A different output (export): not versioned and not journalled.
     *
     * @throws ReviewRefused|InvalidOverrides
     */
    public function publish(ReviewActor $by, bool $dryRun = false, ?string $reportPath = null, ?string $manifestPath = null): PublishResult
    {
        $target = $manifestPath ?? $this->manifestPath;

        if ($dryRun) {
            [$manifest] = $this->compile($reportPath);
            $current = $this->loadCurrent($target);

            return new PublishResult($manifest, null, $this->findingsOf($manifest), ManifestDiff::between($current, $manifest), false, $this->same($current, $manifest));
        }

        return $this->lock->run(function () use ($by, $reportPath, $target): PublishResult {
            [$manifest] = $this->compile($reportPath);

            if (! $this->sameFile($target, $this->manifestPath)) {
                $current = $this->loadCurrent($target);
                // An export is not versioned, but it is journalled like everything else.
                $this->journal->append(['type' => 'export', 'path' => $target, 'manifest_hash' => $manifest->manifestHash, 'tools' => count($manifest->tools)] + $by->toArray() + ['at' => $this->now()]);
                $this->writeManifest($manifest, $target, false);

                return new PublishResult($manifest, null, $this->findingsOf($manifest), ManifestDiff::between($current, $manifest), true);
            }

            return $this->commit($by, $manifest, 'publish', null, []);
        });
    }

    /**
     * Restore a historical version as a NEW version, after re-verifying every
     * tool against the current report, the live router and the app key.
     *
     * @throws ReviewRefused|InvalidOverrides
     */
    public function rollback(int $version, ReviewActor $by, bool $allowDrops = false): PublishResult
    {
        return $this->lock->run(function () use ($version, $by, $allowDrops): PublishResult {
            $target = $this->loadVersion($version);
            [$report] = $this->loadReport(null);

            $fingerprints = new OperationFingerprint;
            $digests = new EvidenceDigest;
            $verified = (new RollbackVerifier(new OperationBinder($this->router), $digests, new OverrideMerger($fingerprints, $digests), $fingerprints))
                ->verify($target, $report, $this->key !== null, $this->allowForced(), $this->overrides->load(), $this->toolsConfig, $this->auditEnabled, new SoftDeleteProbe($this->basePath), $this->suspensions !== null ? fn (string $slug): bool => $this->suspensions->isSuspended($slug) : null);

            if ($verified['dropped'] !== [] && ! $allowDrops) {
                $lines = array_map(static fn (array $d): string => '  '.$d['slug'].': '.$d['reason'], $verified['dropped']);

                throw new ReviewRefused("Rolling back to v{$version} would drop tools that are no longer safe to publish (use --allow-drops):\n".implode("\n", $lines));
            }

            $skipped = $target->skipped;
            foreach ($verified['dropped'] as $d) {
                $skipped[] = ['slug' => $d['slug'], 'reason' => 'dropped by rollback: '.$d['reason']];
            }

            $manifest = ToolManifest::create(gmdate('Y-m-d\TH:i:s\Z'), $this->packageVersion, $target->report, $verified['kept'], $skipped, $this->key);

            return $this->commit($by, $manifest, 'rollback', $version, $verified['dropped']);
        });
    }

    // ------------------------------------------------------------- overrides

    /**
     * @throws ReviewRefused|InvalidOverrides
     */
    public function enable(string $slug, ReviewActor $by, ?string $note = null, ?string $reason = null, bool $destructive = false): Override
    {
        // Anything that is not a read is a write or destructive sign-off (or a refusal naming the gate), never a plain enable.
        [$report] = $this->loadReport(null);
        $candidate = $this->operations($report)[$slug] ?? null;
        $kind = $candidate['kind'] ?? null;

        if ($destructive && $candidate !== null && $kind !== 'destructive') {
            throw new ReviewRefused('"'.$slug.'" is not a destructive operation (kind='.(is_string($kind) ? $kind : 'unknown').'): --destructive only applies to kind=destructive.');
        }

        if ($candidate !== null && $kind === 'destructive') {
            if (! $destructive || $reason === null || trim($reason) === '') {
                throw new ReviewRefused('destructive operations need --destructive and --reason');
            }

            return $this->signOffDestructive($slug, $reason, $by, $note);
        }

        if ($candidate !== null && ($candidate['kind'] ?? null) !== 'read') {
            if ($reason === null || trim($reason) === '') {
                throw new ReviewRefused('"'.$slug.'" is not a read: writes need --reason="..." (at least 20 characters) to be signed off.');
            }

            return $this->signOffWrite($slug, $reason, $by, $note);
        }

        return $this->mutate('enable', $slug, $by, null, $note, function (OverrideSet $set) use ($slug, $by, $note): OverrideSet {
            [$op, $bound, $fp, $why] = $this->context($slug);
            $this->requireRead($op, $slug);
            $fp = $this->requireBound($slug, $bound, $fp, $why);

            if (($op['eligibility']['read_ok'] ?? false) !== true || ($op['has_conflict'] ?? true) !== false) {
                throw new ReviewRefused('"'.$slug.'" is not read_ok on discovered evidence, so enabling is not enough. Use force with a reason.');
            }

            $ov = $this->pinnable($set->get($slug) ?? new Override($slug), $fp);

            return $set->with($ov->withEnabled(true)->withFingerprint($fp)->withReview($by->label, $this->now(), $note));
        });
    }

    /**
     * The developer sign-off that lets a kind = write operation be published (ADR 0013 §1.B). It is pinned to
     * the bound write route and to the write evidence digest (authorization / ownership / classification, never
     * the tests), and replaces the tests box of the discovery write rule and nothing else.
     *
     * @throws ReviewRefused|InvalidOverrides
     */
    public function signOffWrite(string $slug, string $reason, ReviewActor $by, ?string $note = null): Override
    {
        $reason = trim($reason);

        return $this->mutate('write_signoff', $slug, $by, $reason, $note, function (OverrideSet $set) use ($slug, $reason, $by, $note): OverrideSet {
            if (mb_strlen($reason) < 20 || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
                throw new ReviewRefused('A write sign-off needs a reason of 20-500 characters without control characters (--reason).');
            }

            if (! $this->allowWrites()) {
                throw new ReviewRefused('tools.allow_writes is false: writes cannot be signed off. Set AI_ASSISTANT_ALLOW_WRITES=true first.');
            }

            if ($this->key === null) {
                throw new ReviewRefused('A write sign-off needs a signed manifest: app.key is empty.');
            }

            [$op, $bound, $fp, $why] = $this->contextWrite($slug);

            if (($refusal = (new WriteGate)->refusal($op)) !== null) {
                throw new ReviewRefused('"'.$slug.'": '.$refusal.'.');
            }

            if ($bound === null || $fp === null) {
                throw new ReviewRefused('"'.$slug.'" cannot be bound to a live write route ('.$why.'), so there is nothing to sign off.');
            }

            $digest = (new EvidenceDigest)->ofWrite($op);
            $ov = $this->pinnable($set->get($slug) ?? new Override($slug), $fp);

            if ($ov->writeSignoff() !== null && $ov->writeSignoff()['evidence_digest'] !== $digest) {
                throw new ReviewRefused('The write sign-off for "'.$slug.'" is stale. Review it with `ai:review accept '.$slug.'` first.');
            }

            return $set->with($ov->withEnabled(null)->withForce(null)
                ->withWriteSignoff(['reason' => $reason, 'evidence_digest' => $digest])
                ->withFingerprint($fp)
                ->withReview($by->label, $this->now(), $note));
        });
    }

    /**
     * The developer sign-off that lets a kind = destructive operation be published (ADR 0015 §2.C). Pinned to the bound
     * DELETE route, the destructive evidence digest (write evidence plus the soft-delete proof) and the model; it replaces
     * the tests box and nothing else.
     *
     * @throws ReviewRefused|InvalidOverrides
     */
    public function signOffDestructive(string $slug, string $reason, ReviewActor $by, ?string $note = null): Override
    {
        $reason = trim($reason);

        $signed = $this->mutate('destructive_signoff', $slug, $by, $reason, $note, function (OverrideSet $set) use ($slug, $reason, $by, $note): OverrideSet {
            if (mb_strlen($reason) < 20 || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
                throw new ReviewRefused('A destructive sign-off needs a reason of 20-500 characters without control characters (--reason).');
            }

            if (! $this->allowWrites()) {
                throw new ReviewRefused('tools.allow_writes is false: destructive operations cannot be signed off. Set AI_ASSISTANT_ALLOW_WRITES=true first.');
            }

            if (! $this->allowDestructive()) {
                throw new ReviewRefused('tools.allow_destructive is false: destructive operations cannot be signed off. Set AI_ASSISTANT_ALLOW_DESTRUCTIVE=true first.');
            }

            if ($this->key === null) {
                throw new ReviewRefused('A destructive sign-off needs a signed manifest: app.key is empty.');
            }

            if (! $this->auditEnabled) {
                throw new ReviewRefused('destructive tools require audit.enabled');
            }

            [$op, $bound, $fp, $why] = $this->contextDestructive($slug);

            if (($refusal = (new DestructiveGate)->refusal($op)) !== null) {
                throw new ReviewRefused('"'.$slug.'": '.$refusal.'.');
            }

            if (($probe = (new SoftDeleteProbe($this->basePath))->refusal((string) $op['soft_delete']['model'])) !== null) {
                throw new ReviewRefused('"'.$slug.'": '.$probe.'.');
            }

            if ($bound === null || $fp === null) {
                throw new ReviewRefused('"'.$slug.'" cannot be bound to a live destructive route ('.$why.'), so there is nothing to sign off.');
            }

            $digest = (new EvidenceDigest)->ofDestructive($op);
            $ov = $this->pinnable($set->get($slug) ?? new Override($slug), $fp);

            if ($ov->destructiveSignoff() !== null && $ov->destructiveSignoff()['evidence_digest'] !== $digest) {
                throw new ReviewRefused('The destructive sign-off for "'.$slug.'" is stale. Review it with `ai:review accept '.$slug.'` first.');
            }

            return $set->with($ov->withEnabled(null)->withForce(null)->withWriteSignoff(null)
                ->withDestructiveSignoff(['reason' => $reason, 'evidence_digest' => $digest, 'model' => (string) $op['soft_delete']['model']])
                ->withFingerprint($fp)
                ->withReview($by->label, $this->now(), $note));
        });

        // A new sign-off is the only thing that lifts a runtime suspension (the sentinel saw a hard delete).
        $this->suspensions?->clear($slug);

        return $signed;
    }

    /**
     * Everything the developer should see before signing a destructive operation off (ADR 0015 §2.C): the model and
     * trait chain, the delete site, cascades and binding notes, the tests box, the ability and the probe.
     *
     * @return array<string, mixed>
     *
     * @throws ReviewRefused
     */
    public function destructiveBriefing(string $slug): array
    {
        [$op, $bound, $fp, $why] = $this->contextDestructive($slug);
        $soft = is_array($op['soft_delete'] ?? null) ? $op['soft_delete'] : [];
        $model = is_string($soft['model'] ?? null) ? $soft['model'] : null;
        $ability = (new DestructiveConfig($this->destructiveConfig))->ability();

        return [
            'slug' => $slug,
            'kind' => $op['kind'] ?? null,
            'refusal' => (new DestructiveGate)->refusal($op),
            'model' => $model,
            'param' => $soft['param'] ?? null,
            'trait_chain' => array_values(array_map('strval', (array) ($soft['trait_chain'] ?? []))),
            'site' => is_array($soft['site'] ?? null) ? $soft['site'] : null,
            'cascades' => array_values(array_map('strval', (array) ($soft['cascades'] ?? []))),
            'binding_notes' => array_values(array_map('strval', (array) ($soft['binding_notes'] ?? []))),
            'unverified' => array_values(array_map('strval', (array) ($soft['unverified'] ?? []))),
            'tests' => (new DestructiveGate)->testsSatisfied($op),
            'ability' => $ability,
            'ability_defined' => $this->abilityDefined !== null && (bool) ($this->abilityDefined)($ability),
            'probe' => $model !== null ? (new SoftDeleteProbe($this->basePath))->refusal($model) : 'soft-delete probe: the report names no model',
            'binding' => $bound !== null ? ['method' => (string) $bound['binding']['method'], 'uri' => (string) $bound['binding']['uri']] : null,
            'bind_reason' => $fp === null ? $why : null,
        ];
    }

    /**
     * @throws ReviewRefused|InvalidOverrides
     */
    public function disable(string $slug, ReviewActor $by, ?string $note = null): Override
    {
        return $this->mutate('disable', $slug, $by, null, $note, function (OverrideSet $set) use ($slug, $by, $note): OverrideSet {
            $existing = $set->get($slug) ?? new Override($slug);

            // Revoking a write sign-off is the whole disable: `enabled: false` means nothing for a write
            // and would only leave an ineffective override behind.
            if ($existing->writeSignoff() !== null) {
                $ov = $existing->withWriteSignoff(null)->withForce(null)->withEnabled(null);

                return $ov->isEmpty() ? $set->without($slug) : $set->with($ov->withReview($by->label, $this->now(), $note));
            }

            if ($existing->destructiveSignoff() !== null) {
                $ov = $existing->withDestructiveSignoff(null)->withForce(null)->withEnabled(null);

                return $ov->isEmpty() ? $set->without($slug) : $set->with($ov->withReview($by->label, $this->now(), $note));
            }

            $ov = $existing->withEnabled(false)->withForce(null);

            return $set->with($ov->withReview($by->label, $this->now(), $note));
        });
    }

    /**
     * @param  array{name?: ?string, description?: ?string, parameters?: array<string, ?string>}  $changes  null = unset
     *
     * @throws ReviewRefused|InvalidOverrides
     */
    public function edit(string $slug, array $changes, ReviewActor $by, ?string $note = null): Override
    {
        if ($changes === []) {
            throw new ReviewRefused('Nothing to change: pass a name, a description or a parameter description.');
        }

        return $this->mutate('edit', $slug, $by, null, $note, function (OverrideSet $set) use ($slug, $changes, $by, $note): OverrideSet {
            [$op, $bound, $fp, $why] = $this->context($slug);
            $this->requireRead($op, $slug);
            $fp = $this->requireBound($slug, $bound, $fp, $why);
            $ov = $this->pinnable($set->get($slug) ?? new Override($slug), $fp);

            if (array_key_exists('name', $changes)) {
                foreach ($set->all() as $other => $otherOverride) {
                    if ($changes['name'] !== null && $other !== $slug && strtolower((string) $otherOverride->name()) === strtolower($changes['name'])) {
                        throw new InvalidOverrides('name "'.$changes['name'].'" is already used by '.$other.'.');
                    }
                }

                $ov = $ov->withName($changes['name']);
            }

            if (array_key_exists('description', $changes)) {
                $ov = $ov->withDescription($changes['description']);
            }

            if (isset($changes['parameters'])) {
                $parameters = $ov->parameters();
                foreach ($changes['parameters'] as $name => $description) {
                    if ($description === null) {
                        unset($parameters[$name]);
                    } else {
                        $parameters[(string) $name] = $description;
                    }
                }
                $ov = $ov->withParameters($parameters);
            }

            $ov = $ov->withFingerprint($fp)->withReview($by->label, $this->now(), $note);

            return $ov->isEmpty() ? $set->without($slug) : $set->with($ov);
        });
    }

    /**
     * @throws ReviewRefused|InvalidOverrides
     */
    public function forceEnable(string $slug, string $reason, ReviewActor $by): Override
    {
        return $this->mutate('force', $slug, $by, trim($reason), null, function (OverrideSet $set) use ($slug, $reason, $by): OverrideSet {
            [$op, $bound, $fp, $why] = $this->context($slug);
            $this->requireRead($op, $slug);

            if (($op['has_conflict'] ?? true) !== false) {
                throw new ReviewRefused('"'.$slug.'" has a discovery conflict; conflicted reads cannot be forced. Resolve the conflict in code or with an adapter.');
            }

            if (($runtime = RuntimeFlags::crossOwnerRefusal($op)) !== null) {
                throw new ReviewRefused('"'.$slug.'": '.$runtime);
            }

            if (($op['eligibility']['read_ok'] ?? false) === true) {
                throw new ReviewRefused('"'.$slug.'" is already read_ok on discovered evidence; no force is needed.');
            }

            $fp = $this->requireBound($slug, $bound, $fp, $why);

            if ($this->key === null) {
                throw new ReviewRefused('Forced reads need a signed manifest: app.key is empty.');
            }

            if (! $this->allowForced()) {
                throw new ReviewRefused('Forced reads are disabled (tools.allow_forced_reads = false).');
            }

            if (mb_strlen(trim($reason)) < 20) {
                throw new ReviewRefused('A force needs a reason of at least 20 characters.');
            }

            $ov = $this->pinnable($set->get($slug) ?? new Override($slug), $fp);

            return $set->with($ov->withEnabled(null)
                ->withForce(['reason' => trim($reason), 'evidence_digest' => (new EvidenceDigest)->of($op)])
                ->withFingerprint($fp)
                ->withReview($by->label, $this->now(), null));
        });
    }

    /**
     * @throws ReviewRefused|InvalidOverrides
     */
    public function revokeForce(string $slug, ReviewActor $by): Override
    {
        return $this->mutate('unforce', $slug, $by, null, null, function (OverrideSet $set) use ($slug, $by): OverrideSet {
            $ov = $set->get($slug);

            if ($ov === null || $ov->forceEnable() === null) {
                throw new ReviewRefused('"'.$slug.'" has no force_enable override.');
            }

            $ov = $ov->withForce(null)->withReview($by->label, $this->now(), $ov->note());

            return $ov->isEmpty() ? $set->without($slug) : $set->with($ov);
        });
    }

    /**
     * Re-pin the fingerprint (and the evidence digest of a forced read) after
     * the developer reviewed the change. Drops descriptions of parameters that no longer exist.
     *
     * @throws ReviewRefused|InvalidOverrides
     */
    public function accept(string $slug, ReviewActor $by): Override
    {
        return $this->mutate('accept', $slug, $by, null, null, function (OverrideSet $set) use ($slug, $by): OverrideSet {
            $ov = $set->get($slug);

            if ($ov === null) {
                throw new ReviewRefused('"'.$slug.'" has no override to accept.');
            }

            $write = $ov->writeSignoff() !== null;
            $destructive = $ov->destructiveSignoff() !== null;
            [$op, $bound, $fp, $why] = $destructive ? $this->contextDestructive($slug) : ($write ? $this->contextWrite($slug) : $this->context($slug));

            if ($destructive) {
                if (($refusal = (new DestructiveGate)->refusal($op)) !== null) {
                    throw new ReviewRefused('"'.$slug.'": '.$refusal.'; a destructive sign-off cannot be accepted.');
                }

                if (($probe = (new SoftDeleteProbe($this->basePath))->refusal((string) $op['soft_delete']['model'])) !== null) {
                    throw new ReviewRefused('"'.$slug.'": '.$probe.'; a destructive sign-off cannot be accepted.');
                }

                if ($bound === null || $fp === null) {
                    throw new ReviewRefused('"'.$slug.'" cannot be bound to a live destructive route ('.$why.'), so there is nothing to pin the sign-off to.');
                }

                // A sign-off belongs to ONE operation: a re-keyed (moved) override must not carry it over.
                $pinned = $ov->fingerprint();

                if ($pinned === null || ($pinned['action'] ?? null) !== ($fp['action'] ?? null)) {
                    throw new ReviewRefused('"'.$slug.'": the destructive sign-off was given for another operation and cannot be carried over by accept. Reset the override and sign this deletion off again (ai:review enable --destructive).');
                }
            } elseif ($write) {
                if (($refusal = (new WriteGate)->refusal($op)) !== null) {
                    throw new ReviewRefused('"'.$slug.'": '.$refusal.'; a write sign-off cannot be accepted.');
                }

                if ($bound === null || $fp === null) {
                    throw new ReviewRefused('"'.$slug.'" cannot be bound to a live write route ('.$why.'), so there is nothing to pin the sign-off to.');
                }

                // A sign-off belongs to ONE operation: if the pinned action is not this operation's, the override
                // was re-keyed (moved by hand), and the sign-off must not follow it.
                $pinned = $ov->fingerprint();

                if ($pinned === null || ($pinned['action'] ?? null) !== ($fp['action'] ?? null)) {
                    throw new ReviewRefused('"'.$slug.'": the write sign-off was given for another operation and cannot be carried over by accept. Reset the override and sign this write off again (ai:review enable).');
                }
            } else {
                $this->requireRead($op, $slug);
                $fp = $this->requireBound($slug, $bound, $fp, $why);
            }

            $names = array_merge(array_column($fp['path_params'], 'name'), array_column($fp['query_params'], 'name'), array_column($fp['body_params'] ?? [], 'name'));
            $ov = $ov->withParameters(array_intersect_key($ov->parameters(), array_flip($names)));

            if ($write) {
                $ov = $ov->withWriteSignoff(['reason' => $ov->writeSignoff()['reason'], 'evidence_digest' => (new EvidenceDigest)->ofWrite($op)]);
            }

            if ($destructive) {
                $ov = $ov->withDestructiveSignoff(['reason' => $ov->destructiveSignoff()['reason'], 'evidence_digest' => (new EvidenceDigest)->ofDestructive($op), 'model' => (string) $op['soft_delete']['model']]);
            }

            if ($ov->forceEnable() !== null) {
                if (($op['has_conflict'] ?? true) !== false) {
                    throw new ReviewRefused('"'.$slug.'" has a discovery conflict; a forced read cannot be accepted.');
                }

                if (($runtime = RuntimeFlags::crossOwnerRefusal($op)) !== null) {
                    throw new ReviewRefused('"'.$slug.'": '.$runtime);
                }

                $ov = $ov->withForce(['reason' => $ov->forceEnable()['reason'], 'evidence_digest' => (new EvidenceDigest)->of($op)]);
            }

            return $set->with($ov->withFingerprint($fp)->withReview($by->label, $this->now(), $ov->note()));
        });
    }

    /**
     * @throws ReviewRefused|InvalidOverrides
     */
    public function reset(string $slug, ReviewActor $by): void
    {
        $this->mutate('reset', $slug, $by, null, null, function (OverrideSet $set) use ($slug): OverrideSet {
            if ($set->get($slug) === null) {
                throw new ReviewRefused('"'.$slug.'" has no override.');
            }

            return $set->without($slug);
        });
    }

    /**
     * Re-key an orphaned override. It stays stale until `accept`.
     *
     * @throws ReviewRefused|InvalidOverrides
     */
    public function move(string $from, string $to, ReviewActor $by): Override
    {
        return $this->mutate('move', $to, $by, null, null, function (OverrideSet $set) use ($from, $to): OverrideSet {
            $ov = $set->get($from);
            [$report] = $this->loadReport(null);
            $ops = $this->operations($report);

            if ($ov === null) {
                throw new ReviewRefused('"'.$from.'" has no override.');
            }

            if (isset($ops[$from])) {
                throw new ReviewRefused('"'.$from.'" still exists in the discovery report; only orphaned overrides can be moved.');
            }

            if (! isset($ops[$to])) {
                throw new ReviewRefused('Unknown operation "'.$to.'".');
            }

            if ($set->get($to) !== null) {
                throw new ReviewRefused('"'.$to.'" already has an override.');
            }

            // A write sign-off is for ONE operation, reviewed against ITS route: it never moves.
            return $set->without($from)->with((new Override($to, $ov->toArray()))->withWriteSignoff(null)->withDestructiveSignoff(null));
        }, $from);
    }

    /**
     * Whether the override of $slug carries a destructive sign-off (what `move` would drop).
     */
    public function hasDestructiveSignoff(string $slug): bool
    {
        $ov = $this->overrides->load()->get($slug);

        return $ov !== null && $ov->destructiveSignoff() !== null;
    }

    /**
     * Whether the override of $slug carries a write sign-off (what `move` would drop).
     */
    public function hasWriteSignoff(string $slug): bool
    {
        $ov = $this->overrides->load()->get($slug);

        return $ov !== null && $ov->writeSignoff() !== null;
    }

    /**
     * Remove every orphaned override.
     *
     * @return list<string> removed slugs
     *
     * @throws ReviewRefused|InvalidOverrides
     */
    public function pruneOrphaned(ReviewActor $by): array
    {
        return $this->lock->run(function () use ($by): array {
            [$report] = $this->loadReport(null);
            $ops = $this->operations($report);
            $removed = [];

            foreach ($this->overrides->load()->all() as $slug => $ov) {
                if (! isset($ops[$slug])) {
                    $this->reset($slug, $by);
                    $removed[] = $slug;
                }
            }

            return $removed;
        });
    }

    // -------------------------------------------------------------- internals

    /**
     * @param  callable(OverrideSet): OverrideSet  $change
     */
    private function mutate(string $action, string $slug, ReviewActor $by, ?string $reason, ?string $note, callable $change, ?string $beforeSlug = null): Override
    {
        return $this->lock->run(function () use ($action, $slug, $by, $reason, $note, $change, $beforeSlug): Override {
            // A review action that cannot be journalled does not happen.
            $this->journal->assertWritable();

            $set = $this->overrides->load();
            $before = $set->get($beforeSlug ?? $slug);
            $new = $change($set);
            $after = $new->get($slug);

            $record = [
                'action' => $action,
                'slug' => $slug,
                'changes' => $this->changes($before, $after),
            ] + $by->toArray() + [
                'reason' => $reason,
                'note' => $note !== null ? mb_substr($note, 0, 500) : null,
                'at' => $this->now(),
            ];

            $this->journal->append(['type' => 'review_action'] + $record);

            try {
                $this->overrides->save($new);
            } catch (\Throwable $e) {
                try {
                    $this->journal->append(['type' => 'review_action_failed', 'action' => $action, 'slug' => $slug, 'at' => $this->now()]);
                } catch (\Throwable) {
                }

                throw $e;
            }

            $this->audit->reviewAction($record);

            return $after ?? new Override($slug);
        });
    }

    /**
     * @return array{0: ToolManifest, 1: OverrideSet, 2: array<string, mixed>}
     */
    private function compile(?string $reportPath): array
    {
        $set = $this->overrides->load();
        [$report, $path, $sha] = $this->loadReport($reportPath);

        try {
            $manifest = (new ManifestPublisher($this->router, $this->toolsConfig, $this->packageVersion, $this->key, $this->auditEnabled, new SoftDeleteProbe($this->basePath)))
                ->publish($report, $path, $sha, $this->now(), $set);
        } catch (\InvalidArgumentException $e) {
            throw new ReviewRefused($e->getMessage());
        }

        $provenance = $set->sha256() !== null ? ['path' => $this->relative($this->overrides->path()), 'sha256' => $set->sha256()] : null;

        return [$manifest->withReview($provenance, $manifest->reviewFindings), $set, $report];
    }

    /**
     * Version, journal and write a compiled manifest (publish or rollback). Caller holds the lock.
     *
     * @param  list<array{slug: string, reason: string}>  $dropped
     */
    private function commit(ReviewActor $by, ToolManifest $manifest, string $action, ?int $rolledBackFrom, array $dropped): PublishResult
    {
        $current = $this->loadCurrent($this->manifestPath);
        // The parent comes from VERIFIED history, never from the unsigned `version` key of the manifest.
        $currentVersion = $current === null ? null : $this->versions->findByHash($current->manifestHash)?->number;
        $diff = ManifestDiff::between($current, $manifest);
        $findings = $this->findingsOf($manifest);

        if ($this->same($current, $manifest)) {
            $this->journal->append(['type' => 'tools_published', 'unchanged' => true] + $this->publishRecord($action, $by, $manifest, $currentVersion, $currentVersion, null, $diff));

            return new PublishResult($current, $currentVersion, $findings, $diff, false, true);
        }

        // A publish that cannot be journalled does not happen.
        $this->journal->assertWritable();
        $versioned = $this->versions->record($manifest, $currentVersion, $rolledBackFrom);
        $record = $this->publishRecord($action, $by, $versioned, (int) $versioned->version, $currentVersion, $rolledBackFrom, $diff);

        try {
            $this->journal->append(['type' => 'tools_published', 'unchanged' => false] + $record);
        } catch (\Throwable $e) {
            $this->versions->delete((int) $versioned->version);

            throw $e instanceof ReviewRefused ? $e : new ReviewRefused($e->getMessage());
        }

        try {
            $this->writeManifest($versioned, $this->manifestPath, true);
        } catch (\Throwable $e) {
            $this->versions->delete((int) $versioned->version);

            // The line above says it happened: say, in the append-only journal, that it did not.
            try {
                $this->journal->append(['type' => 'tools_publish_failed', 'action' => $action, 'version' => $versioned->version, 'manifest_hash' => $versioned->manifestHash, 'reason' => mb_substr($e->getMessage(), 0, 200)] + $by->toArray() + ['at' => $this->now()]);
            } catch (\Throwable) {
            }

            throw $e instanceof ReviewRefused ? $e : new ReviewRefused($e->getMessage());
        }

        $this->versions->prune($versioned->version);
        $this->audit->toolsPublished($record);

        return new PublishResult($versioned, $versioned->version, $findings, $diff, true, false, $dropped);
    }

    /**
     * @return array<string, mixed>
     */
    private function publishRecord(string $action, ReviewActor $by, ToolManifest $manifest, ?int $version, ?int $parent, ?int $rolledBackFrom, ManifestDiff $diff): array
    {
        $counts = [];
        foreach ($manifest->reviewFindings as $f) {
            $counts[$f['status']] = ($counts[$f['status']] ?? 0) + 1;
        }

        return [
            'action' => $action,
            'version' => $version,
            'parent_version' => $manifest->parentVersion ?? $parent,
            'rolled_back_from' => $rolledBackFrom,
            'manifest_hash' => $manifest->manifestHash,
            'tools' => count($manifest->tools),
            'added' => $diff->slugs('added'),
            'removed' => $diff->slugs('removed'),
            'changed' => $diff->slugs('changed'),
            'forced' => array_values(array_map(static fn ($t): string => $t->slug, array_filter($manifest->tools, static fn ($t): bool => $t->isForced()))),
            'findings' => $counts,
            'overrides_sha256' => $manifest->overrides['sha256'] ?? null,
        ] + $by->toArray() + ['at' => $this->now()];
    }

    private function writeManifest(ToolManifest $manifest, string $path, bool $default): void
    {
        $dir = dirname($path);

        if (! OutputDirectory::ensure($dir, $default || $path === (string) ($this->toolsConfig['manifest_path'] ?? ''))) {
            throw new ReviewRefused('Could not create manifest directory: '.$dir);
        }

        if (! AtomicFile::put($path, $manifest->toJson())) {
            throw new ReviewRefused('Could not write manifest: '.$path);
        }
    }

    /**
     * Is $a the same file as $b? Compared by resolved directory + basename, so
     * relative, `./` and symlinked spellings of the live manifest are the live manifest.
     */
    private function sameFile(string $a, string $b): bool
    {
        $resolve = static function (string $path): ?string {
            $dir = realpath(dirname($path));

            return $dir === false ? null : $dir.'/'.basename($path);
        };

        $ra = $resolve($a);
        $rb = $resolve($b);

        if ($ra === null || $rb === null) {
            return $a === $b;
        }

        // A manifest that is itself a symlink resolves to its target.
        foreach ([&$ra, &$rb] as &$resolved) {
            if (is_link($resolved) && ($real = realpath($resolved)) !== false) {
                $resolved = $real;
            }
        }

        return $ra === $rb;
    }

    private function same(?ToolManifest $current, ToolManifest $fresh): bool
    {
        return $current !== null && $current->manifestHash === $fresh->manifestHash && $current->skipped === $fresh->skipped;
    }

    /**
     * Reads the file directly (no process-wide memo) and verifies it; an
     * absent or invalid manifest is "no current manifest".
     */
    private function loadCurrent(string $path): ?ToolManifest
    {
        clearstatcache(true, $path);

        $json = is_file($path) ? @file_get_contents($path) : false;

        if ($json === false) {
            return null;
        }

        try {
            return ToolManifest::fromJson($json, $this->key);
        } catch (ManifestInvalid) {
            return null;
        }
    }

    /**
     * @throws ReviewRefused
     */
    private function loadVersion(int $number): ToolManifest
    {
        try {
            return $this->versions->load($number);
        } catch (ManifestInvalid $e) {
            throw new ReviewRefused('Version '.$number.' cannot be used: '.$e->getMessage());
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: string, 2: string} [report, path, sha256]
     *
     * @throws ReviewRefused
     */
    private function loadReport(?string $path): array
    {
        $path = $path ?? $this->reportPath;
        $json = is_file($path) ? @file_get_contents($path) : false;

        if ($json === false) {
            throw new ReviewRefused('Discovery report not found: '.$path.'. Run ai:discover first.');
        }

        $report = json_decode($json, true);

        if (! is_array($report)) {
            throw new ReviewRefused('Discovery report is not valid JSON: '.$path);
        }

        return [$report, $path, hash('sha256', $json)];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, array<string, mixed>>
     */
    private function operations(array $report): array
    {
        $ops = [];
        foreach (is_array($report['operations'] ?? null) ? $report['operations'] : [] as $op) {
            if (is_array($op) && is_string($op['slug'] ?? null) && $op['slug'] !== '') {
                $ops[$op['slug']] = $op;
            }
        }

        return $ops;
    }

    /**
     * @return array{0: array<string, mixed>, 1: ?array<string, mixed>, 2: ?array<string, mixed>, 3: ?string} [op, bound, fingerprint, bindReason]
     *
     * @throws ReviewRefused
     */
    private function context(string $slug): array
    {
        [$report] = $this->loadReport(null);
        $op = $this->operations($report)[$slug] ?? null;

        if ($op === null) {
            throw new ReviewRefused('Unknown operation "'.$slug.'" (not in the discovery report).');
        }

        [$bound, $why] = (new OperationBinder($this->router))->bind($op);

        return [$op, $bound, $bound !== null ? (new OperationFingerprint)->of($bound) : null, $why];
    }

    /**
     * Like context(), bound as a WRITE.
     *
     * @return array{0: array<string, mixed>, 1: ?array<string, mixed>, 2: ?array<string, mixed>, 3: ?string} [op, bound, fingerprint, bindReason]
     *
     * @throws ReviewRefused
     */
    private function contextWrite(string $slug): array
    {
        [$report] = $this->loadReport(null);
        $op = $this->operations($report)[$slug] ?? null;

        if ($op === null) {
            throw new ReviewRefused('Unknown operation "'.$slug.'" (not in the discovery report).');
        }

        [$bound, $why] = (new OperationBinder($this->router))->bindWrite($op);

        return [$op, $bound, $bound !== null ? (new OperationFingerprint)->of($bound) : null, $why];
    }

    /**
     * Like context(), bound as a DESTRUCTIVE operation.
     *
     * @return array{0: array<string, mixed>, 1: ?array<string, mixed>, 2: ?array<string, mixed>, 3: ?string} [op, bound, fingerprint, bindReason]
     *
     * @throws ReviewRefused
     */
    private function contextDestructive(string $slug): array
    {
        [$report] = $this->loadReport(null);
        $op = $this->operations($report)[$slug] ?? null;

        if ($op === null) {
            throw new ReviewRefused('Unknown operation "'.$slug.'" (not in the discovery report).');
        }

        [$bound, $why] = (new OperationBinder($this->router))->bindDestructive($op);

        return [$op, $bound, $bound !== null ? (new OperationFingerprint)->of($bound) : null, $why];
    }

    /**
     * The `ai:review list --status=destructive` view of one destructive operation: signed_off, candidate (every gate
     * passes and the route binds, no sign-off yet) or ineligible (with the failing gate, verdict or binding reason).
     *
     * @param  array<string, mixed>  $op
     * @return array<string, mixed>
     */
    private function destructiveSummary(array $op, bool $signed, DestructiveGate $gate, OperationBinder $binder): array
    {
        $refusal = $gate->refusal($op);
        [$bound, $why] = $binder->bindDestructive($op);
        $soft = is_array($op['soft_delete'] ?? null) ? $op['soft_delete'] : [];
        $model = is_string($soft['model'] ?? null) ? $soft['model'] : null;
        $probe = $refusal === null && $model !== null ? (new SoftDeleteProbe($this->basePath))->refusal($model) : null;

        // The probe is a lock like the others: a model that does not soft-delete at runtime is not a candidate.
        $blocker = $refusal ?? $probe ?? ($bound === null ? (string) $why : null);

        $suspended = $signed && $this->suspensions !== null && $this->suspensions->isSuspended((string) ($op['slug'] ?? ''));

        return [
            'state' => $suspended ? 'suspended' : ($signed ? 'signed_off' : ($blocker === null ? 'candidate' : 'ineligible')),
            'refusal' => $blocker,
            'verdict' => is_string($soft['verdict'] ?? null) ? $soft['verdict'] : null,
            'model' => $model,
            'tests' => $gate->testsSatisfied($op),
            'reasons' => array_values(array_map('strval', array_filter((array) ($op['eligibility']['write_reasons'] ?? []), 'is_scalar'))),
            'binding' => $bound === null ? null : ['method' => (string) $bound['binding']['method'], 'uri' => (string) $bound['binding']['uri'], 'middleware' => $bound['authz_middleware']],
        ];
    }

    /**
     * Method, URI and body fields of the live write route, for the review display.
     *
     * @param  array<string, mixed>  $op
     * @return ?array{method: string, uri: string, body_params: list<string>, middleware: list<string>}
     */
    private function writeBindingSummary(OperationBinder $binder, array $op): ?array
    {
        [$bound] = $binder->bindWrite($op);

        return $bound === null ? null : [
            'method' => (string) $bound['binding']['method'],
            'uri' => (string) $bound['binding']['uri'],
            'body_params' => $bound['binding']['body_params'],
            'middleware' => $bound['authz_middleware'],
        ];
    }

    /**
     * @param  ?array<string, mixed>  $bound
     * @param  ?array<string, mixed>  $fingerprint
     * @return array<string, mixed> the fingerprint to pin
     *
     * @throws ReviewRefused
     */
    private function requireBound(string $slug, ?array $bound, ?array $fingerprint, ?string $why): array
    {
        if ($bound === null || $fingerprint === null) {
            throw new ReviewRefused('"'.$slug.'" cannot be bound to a live GET route ('.$why.'), so there is nothing to pin an override to.');
        }

        return $fingerprint;
    }

    /**
     * @param  array<string, mixed>  $op
     */
    private function requireRead(array $op, string $slug): void
    {
        if (($op['kind'] ?? null) !== 'read') {
            throw new ReviewRefused('"'.$slug.'" is not a read operation; writes can never be published.');
        }
    }

    /**
     * Pinning a new fingerprint would silently un-stale suspended fields, so a
     * stale or unpinned override must be reviewed with `accept` first.
     *
     * @param  array<string, mixed>  $fingerprint
     */
    private function pinnable(Override $ov, array $fingerprint): Override
    {
        if ($ov->isEmpty() || $ov->isPlainDisable() || ! $ov->hasSuspendable()
            || ($ov->fingerprint() !== null && (new OperationFingerprint)->equals($ov->fingerprint(), $fingerprint))) {
            return $ov;
        }

        throw new ReviewRefused('The override for "'.$ov->slug.'" is stale or unpinned. Review it with `ai:review accept '.$ov->slug.'` first.');
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    private function changes(?Override $a, ?Override $b): array
    {
        $x = $a !== null ? $a->toArray() : [];
        $y = $b !== null ? $b->toArray() : [];
        $out = [];

        foreach (['enabled', 'name', 'description', 'parameters', 'force_enable', 'write_signoff', 'destructive_signoff', 'fingerprint'] as $field) {
            if (Canonical::json($x[$field] ?? null) !== Canonical::json($y[$field] ?? null)) {
                $out[$field] = [$this->brief($field, $x[$field] ?? null), $this->brief($field, $y[$field] ?? null)];
            }
        }

        return $out;
    }

    /**
     * @param  mixed  $value
     */
    private function brief(string $field, $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($field === 'fingerprint') {
            return 'pinned';
        }

        if ($field === 'force_enable' || $field === 'write_signoff' || $field === 'destructive_signoff') {
            $value = (string) $value['reason'];
        } elseif (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        } elseif (is_array($value)) {
            $value = Canonical::json($value);
        }

        return mb_substr((string) $value, 0, 200);
    }

    /**
     * @param  array<string, mixed>  $op
     * @return list<array{category: string, strength: string, statement: string}>
     */
    private function evidenceSummary(array $op): array
    {
        $out = [];
        foreach (is_array($op['evidence'] ?? null) ? $op['evidence'] : [] as $e) {
            if (is_array($e) && in_array($e['category'] ?? null, ['authentication', 'authorization', 'ownership', 'read_write'], true)) {
                $out[] = ['category' => (string) $e['category'], 'strength' => (string) ($e['strength'] ?? ''), 'statement' => (string) ($e['statement'] ?? '')];
            }
        }

        return $out;
    }

    /**
     * @return list<ReviewFinding>
     */
    private function findingsOf(ToolManifest $manifest): array
    {
        $out = [];
        foreach ($manifest->reviewFindings as $f) {
            $finding = ReviewFinding::fromArray($f);
            if ($finding !== null) {
                $out[] = $finding;
            }
        }

        return $out;
    }

    /**
     * @return list<ReviewFinding>
     */
    private function findingsFor(ToolManifest $manifest, string $slug): array
    {
        return array_values(array_filter($this->findingsOf($manifest), static fn (ReviewFinding $f): bool => $f->slug === $slug));
    }

    private function allowWrites(): bool
    {
        return (bool) ($this->toolsConfig['allow_writes'] ?? false);
    }

    private function allowDestructive(): bool
    {
        return (bool) ($this->toolsConfig['allow_destructive'] ?? false);
    }

    private function allowForced(): bool
    {
        return (bool) ($this->toolsConfig['allow_forced_reads'] ?? true);
    }

    private function relative(string $path): string
    {
        $base = rtrim($this->basePath, '/').'/';

        // Never an absolute path: relative to the base path, or just the file name.
        return str_starts_with($path, $base) ? substr($path, strlen($base)) : basename($path);
    }

    private function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
