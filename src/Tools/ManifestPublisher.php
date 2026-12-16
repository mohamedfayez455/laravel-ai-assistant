<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use MohamedFayez\AiAssistant\Review\EvidenceDigest;
use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Review\OperationFingerprint;
use MohamedFayez\AiAssistant\Review\Override;
use MohamedFayez\AiAssistant\Review\OverrideMerger;
use MohamedFayez\AiAssistant\Review\OverrideSet;
use MohamedFayez\AiAssistant\Review\ReviewFinding;
use MohamedFayez\AiAssistant\Review\SoftDeleteProbe;
use MohamedFayez\AiAssistant\Review\SourcePrecedence;
use MohamedFayez\AiAssistant\Review\WriteGate;

/**
 * Turns a discovery report into a ToolManifest. Runs in the booted host app so
 * every bound entry point can be verified against the LIVE router.
 *
 * Qualification is fixed here and is NOT configurable: only `read` operations
 * with eligibility.read_ok = true and no conflict, reachable by a named/plain
 * GET controller route that still exists, are ever published. Config can only
 * narrow the set (tools.exclude, tools.include with auto_enable_reads = false).
 */
final class ManifestPublisher
{
    /**
     * @param  array<string, mixed>  $config  The `ai-assistant.tools` config.
     * @param  bool  $auditEnabled  `ai-assistant.audit.enabled`: destructive tools are published only while it is on (fail closed).
     */
    public function __construct(
        private Router $router,
        private array $config,
        private string $packageVersion,
        private ?string $hashKey = null,
        private bool $auditEnabled = false,
        private ?SoftDeleteProbe $probe = null,
    ) {}

    /**
     * @param  array<string, mixed>  $report  Decoded discovery.json.
     * @param  ?OverrideSet  $overrides  Developer overrides; null or empty = behaves exactly as 1.1.
     *                                   Findings are returned in the manifest's (unsigned) review_findings.
     *
     * @throws \InvalidArgumentException when the report is not a discovery report
     * @throws InvalidOverrides when two applied overrides use the same tool name
     */
    public function publish(array $report, string $reportPath, string $reportSha256, string $generatedAt, ?OverrideSet $overrides = null): ToolManifest
    {
        $operations = $report['operations'] ?? null;

        if (! is_array($operations)) {
            throw new \InvalidArgumentException('Not a discovery report: "operations" is missing.');
        }

        $schemaVersion = (string) ($report['meta']['schema_version'] ?? '');
        if (! str_starts_with($schemaVersion, '1.')) {
            throw new \InvalidArgumentException('Unsupported discovery report schema_version "'.$schemaVersion.'".');
        }

        $exclude = $this->patterns('exclude');
        $include = $this->patterns('include');
        $auto = (bool) ($this->config['auto_enable_reads'] ?? true);
        $allowForced = (bool) ($this->config['allow_forced_reads'] ?? true);
        $allowWrites = (bool) ($this->config['allow_writes'] ?? false);
        $allowDestructive = (bool) ($this->config['allow_destructive'] ?? false);
        $descriptions = is_array($this->config['descriptions'] ?? null) ? $this->config['descriptions'] : [];
        $overrides ??= OverrideSet::empty();

        $binder = new OperationBinder($this->router);
        $merger = new OverrideMerger(new OperationFingerprint, new EvidenceDigest);
        $precedence = new SourcePrecedence;

        $candidates = [];
        $skipped = [];
        $findings = [];
        $seen = [];

        foreach ($operations as $op) {
            if (! is_array($op) || ! is_string($op['slug'] ?? null) || $op['slug'] === '') {
                continue;
            }

            $slug = $op['slug'];
            $seen[$slug] = true;
            $ov = $overrides->get($slug);

            if ($ov !== null && $ov->isEmpty()) {
                $ov = null;
            }

            if ($ov === null) {
                // The 1.1 path, untouched.
                $reason = $this->rejection($op, $slug, $auto, $include, $exclude);

                if ($reason === null) {
                    [$bound, $reason] = $binder->bind($op);

                    if ($bound !== null) {
                        $candidates[] = ['op' => $op, 'bound' => $bound, 'ov' => null, 'forced' => false];

                        continue;
                    }
                }

                $skipped[] = ['slug' => $slug, 'reason' => (string) $reason];

                continue;
            }

            // A write needs a developer sign-off (ADR 0013); every other combination keeps the 1.4 path below.
            if ($ov->writeSignoff() !== null) {
                if (($op['kind'] ?? null) === 'write') {
                    if ($this->excluded($slug, $exclude)) {
                        $skipped[] = ['slug' => $slug, 'reason' => 'excluded by tools.exclude'];

                        continue;
                    }

                    if ($ov->enabled() === false) {
                        $skipped[] = ['slug' => $slug, 'reason' => 'disabled by review override'];

                        continue;
                    }

                    [$bound, $why] = $binder->bindWrite($op);
                    $decision = $merger->decideWrite($op, $ov, $bound, $why, $this->hashKey !== null, $allowWrites);
                    $findings = array_merge($findings, $decision['findings']);

                    if ($decision['skip'] !== null) {
                        $skipped[] = ['slug' => $slug, 'reason' => $decision['skip']];

                        continue;
                    }

                    $candidates[] = ['op' => $op, 'bound' => $bound, 'ov' => $ov, 'forced' => false, 'write' => true];

                    continue;
                }

                $kind = $op['kind'] ?? null;
                $findings[] = new ReviewFinding($slug, ReviewFinding::WRITE_REFUSED, 'write_signoff on an operation that is kind='.(is_string($kind) ? $kind : 'unknown').'; only kind=write can be signed off');
            }

            // A destructive tool needs a developer sign-off and every lock of ADR 0015 §2; anything else keeps the 1.6 path below.
            if ($ov->destructiveSignoff() !== null) {
                if (($op['kind'] ?? null) === 'destructive') {
                    if ($this->excluded($slug, $exclude)) {
                        $skipped[] = ['slug' => $slug, 'reason' => 'excluded by tools.exclude'];

                        continue;
                    }

                    if ($ov->enabled() === false) {
                        $skipped[] = ['slug' => $slug, 'reason' => 'disabled by review override'];

                        continue;
                    }

                    [$bound, $why] = $binder->bindDestructive($op);
                    $decision = $merger->decideDestructive($op, $ov, $bound, $why, $this->hashKey !== null, $allowWrites, $allowDestructive, $this->auditEnabled, $this->probe ?? new SoftDeleteProbe);
                    $findings = array_merge($findings, $decision['findings']);

                    if ($decision['skip'] !== null) {
                        $skipped[] = ['slug' => $slug, 'reason' => $decision['skip']];

                        continue;
                    }

                    $candidates[] = ['op' => $op, 'bound' => $bound, 'ov' => $ov, 'forced' => false, 'destructive' => true];

                    continue;
                }

                $kind = $op['kind'] ?? null;
                $findings[] = new ReviewFinding($slug, ReviewFinding::DESTRUCTIVE_REFUSED, 'destructive_signoff on kind='.(is_string($kind) ? $kind : 'unknown'));
            }

            // Hard gates 1 and 2 come first and nothing an override says can change them.
            if (($op['kind'] ?? null) !== 'read') {
                $kind = $op['kind'] ?? null;
                $skipped[] = ['slug' => $slug, 'reason' => 'kind='.(is_string($kind) ? $kind : 'unknown')];
                $findings[] = new ReviewFinding($slug, ReviewFinding::INEFFECTIVE_KIND, 'the operation is not a read; the override has no effect');

                continue;
            }

            if ($this->excluded($slug, $exclude)) {
                $skipped[] = ['slug' => $slug, 'reason' => 'excluded by tools.exclude'];

                continue;
            }

            [$bound, $why] = $binder->bind($op);
            $decision = $merger->decide($op, $ov, $bound, $why, $auto, $include, $this->hashKey !== null, $allowForced);
            $findings = array_merge($findings, $decision['findings']);

            if ($decision['skip'] !== null) {
                $skipped[] = ['slug' => $slug, 'reason' => $decision['skip']];

                continue;
            }

            $candidates[] = ['op' => $op, 'bound' => $bound, 'ov' => $decision['fresh'] ? $ov : null, 'forced' => $decision['forced']];
        }

        // Developer names are unique among the APPLIED (fresh) overrides only: two of those
        // would make a model-visible ambiguity, so the publish aborts. A stale or
        // orphaned override that merely shares a name is a finding.
        $applied = [];
        foreach ($candidates as $c) {
            $name = $precedence->name($c['ov']);

            if ($name !== null) {
                if (isset($applied[strtolower($name)])) {
                    throw new InvalidOverrides('name "'.$name.'" is used by both '.$applied[strtolower($name)].' and '.$c['op']['slug'].'.');
                }

                $applied[strtolower($name)] = $c['op']['slug'];
            }
        }

        foreach ($overrides->all() as $slug => $ov) {
            if ($ov->name() !== null && isset($applied[strtolower($ov->name())]) && $applied[strtolower($ov->name())] !== $slug) {
                $findings[] = new ReviewFinding($slug, ReviewFinding::NAME_COLLISION, 'name "'.$ov->name().'" is also used by '.$applied[strtolower($ov->name())].'; resolve it before accepting this override');
            }
        }

        // Fresh developer names are reserved first; the rest get auto names that avoid them.
        $reserved = [];
        $autoSlugs = [];
        foreach ($candidates as $c) {
            $name = $precedence->name($c['ov']);
            if ($name !== null) {
                $reserved[] = $name;
            } else {
                $autoSlugs[] = $c['op']['slug'];
            }
        }

        $names = (new ToolNamer)->assign($autoSlugs, $reserved);
        $tools = [];

        foreach ($candidates as $c) {
            $op = $c['op'];
            $slug = $op['slug'];
            $ov = $c['ov'];
            $binding = $c['bound']['binding'];
            $configText = isset($descriptions[$slug]) && is_string($descriptions[$slug]) ? $descriptions[$slug] : null;
            $destructive = ($c['destructive'] ?? false) === true;
            $write = ($c['write'] ?? false) === true || $destructive;
            $baseline = $write
                ? trim((string) ($op['description'] ?? ''))
                : trim(trim((string) ($op['description'] ?? '')).' Read-only. Returns JSON from GET '.$binding['uri'].'.');

            if ($precedence->configShadowed($configText, $ov)) {
                $findings[] = new ReviewFinding($slug, ReviewFinding::CONFIG_DESCRIPTION_SHADOWED, 'overrides.json sets the description; tools.descriptions is ignored for this operation');
            }

            $description = $precedence->description($baseline, $configText, $ov);

            if ($destructive) {
                $model = explode('\\', (string) $binding['soft_delete']['model']);
                $description = trim($description.' '.ToolDefinition::DESTRUCTIVE_MARKER.' proposes DELETE '.$binding['uri'].'; the '.end($model).' is archived (soft-deleted) and can be restored by an administrator. Runs only after the user confirms with their password. Call it only when the user explicitly asked to delete this record.');
            } elseif ($write) {
                $description = trim($description.' Changes data: proposes '.$binding['method'].' '.$binding['uri'].'; runs only after the user confirms.');
            }

            $tools[] = new ToolDefinition(
                $precedence->name($ov) ?? $names[$slug],
                $slug,
                $description,
                $precedence->schema($c['bound']['built']['schema'], $ov),
                $binding,
                $this->reviewBlock($ov, $c['forced'], $write && ! $destructive, $write ? $this->writeTests($op) : false, $destructive),
                $destructive ? 'destructive' : ($write ? 'write' : 'read'),
                $write,
            );
        }

        foreach ($overrides->all() as $slug => $ov) {
            if (! isset($seen[$slug])) {
                $findings[] = new ReviewFinding($slug, ReviewFinding::ORPHANED, $this->orphanDetail($ov, $operations, $binder));
            }
        }

        $manifest = ToolManifest::create($generatedAt, $this->packageVersion, [
            'path' => $reportPath,
            'sha256' => $reportSha256,
            'generated_at' => (string) ($report['meta']['generated_at'] ?? ''),
        ], $tools, $skipped, $this->hashKey);

        return $findings === [] ? $manifest : $manifest->withReview(null, array_map(static fn (ReviewFinding $f): array => $f->toArray(), $findings));
    }

    /**
     * The signed provenance of a tool that took anything from an override.
     *
     * @return ?array<string, mixed>
     */
    private function reviewBlock(?Override $fresh, bool $forced, bool $write = false, bool $tests = false, bool $destructive = false): ?array
    {
        if ($fresh === null) {
            return null;
        }

        $fields = array_values(array_filter($fresh->fields(), static fn (string $f): bool => $forced || $f !== 'force_enable'));

        if ($fields === []) {
            return null;
        }

        $review = ['source' => SourcePrecedence::DEVELOPER_MODIFIED, 'fields' => $fields, 'forced' => $forced];

        if ($forced) {
            $force = (array) $fresh->forceEnable();
            $review['force_reason'] = trim((string) $force['reason']);
            $review['evidence_digest'] = (string) $force['evidence_digest'];
        }

        if ($write) {
            $signoff = (array) $fresh->writeSignoff();
            $review['write_signoff'] = [
                'reason' => trim((string) $signoff['reason']),
                'evidence_digest' => (string) $signoff['evidence_digest'],
                'tests' => $tests,
            ];
        }

        if ($destructive) {
            $signoff = (array) $fresh->destructiveSignoff();
            $review['destructive_signoff'] = [
                'reason' => trim((string) $signoff['reason']),
                'evidence_digest' => (string) $signoff['evidence_digest'],
                'tests' => $tests,
                'model' => (string) $signoff['model'],
            ];
        }

        return $review;
    }

    /**
     * @param  array<string, mixed>  $op
     */
    private function writeTests(array $op): bool
    {
        return (new WriteGate)->testsSatisfied($op);
    }

    /**
     * @param  list<mixed>  $operations
     */
    private function orphanDetail(Override $ov, array $operations, OperationBinder $binder): string
    {
        $detail = 'the operation is not in the discovery report';

        if ($ov->fingerprint() === null) {
            return $detail;
        }

        $fingerprints = new OperationFingerprint;

        foreach ($operations as $op) {
            if (! is_array($op) || ! is_string($op['slug'] ?? null)) {
                continue;
            }

            [$bound] = $binder->bind($op);

            if ($bound !== null && $fingerprints->equals($ov->fingerprint(), $fingerprints->of($bound))) {
                return $detail.'; the same route is now "'.$op['slug'].'": ai:review move '.$ov->slug.' --to='.$op['slug'];
            }
        }

        return $detail;
    }

    /**
     * Case-sensitive slug match; `*` is a wildcard.
     */
    public static function matches(string $slug, string $pattern): bool
    {
        $regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/s';

        return preg_match($regex, $slug) === 1;
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  list<string>  $include
     * @param  list<string>  $exclude
     */
    private function rejection(array $op, string $slug, bool $auto, array $include, array $exclude): ?string
    {
        $kind = $op['kind'] ?? null;

        if ($kind !== 'read') {
            return 'kind='.(is_string($kind) ? $kind : 'unknown');
        }

        if (($op['eligibility']['read_ok'] ?? false) !== true) {
            return 'not read_ok';
        }

        if (($op['has_conflict'] ?? true) !== false) {
            return 'conflicted';
        }

        foreach ($exclude as $pattern) {
            if (self::matches($slug, $pattern)) {
                return 'excluded by tools.exclude';
            }
        }

        if (! $auto) {
            foreach ($include as $pattern) {
                if (self::matches($slug, $pattern)) {
                    return null;
                }
            }

            return 'not in tools.include (auto_enable_reads=false)';
        }

        return null;
    }

    /**
     * The route's action as `Class@method` (an invokable controller is reported
     * by Laravel as just `Class`).
     */
    public static function routeAction(Route $route): string
    {
        return OperationBinder::routeAction($route);
    }

    /**
     * @param  list<string>  $exclude
     */
    private function excluded(string $slug, array $exclude): bool
    {
        foreach ($exclude as $pattern) {
            if (self::matches($slug, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function patterns(string $key): array
    {
        $value = $this->config[$key] ?? [];

        return is_array($value) ? array_values(array_filter(array_map('strval', $value), static fn (string $p): bool => $p !== '')) : [];
    }
}
