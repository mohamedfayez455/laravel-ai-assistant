<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use MohamedFayez\AiAssistant\Tools\ManifestPublisher;

/**
 * Steps 3-7 of ADR 0010 §4 for ONE operation that has an override: freshness,
 * suspension, the ForceGate and the publication policy. It never widens the
 * hard gates (kind, GET, closure, package route, conflict): those are decided
 * before / outside it.
 */
final class OverrideMerger
{
    public const FRESH = 'fresh';

    public const STALE = 'stale';

    public const UNPINNED = 'unpinned';

    public function __construct(private OperationFingerprint $fingerprints, private EvidenceDigest $digests) {}

    /**
     * @param  array<string, mixed>  $op
     * @param  ?array{route: mixed, built: array<string, mixed>, binding: array<string, mixed>}  $bound
     * @return array{0: string, 1: ?string} [fresh|stale|unpinned, detail]
     */
    public function status(array $op, ?array $bound, ?string $bindReason, Override $ov): array
    {
        if ($ov->isPlainDisable()) {
            return [self::FRESH, null];
        }

        if ($ov->fingerprint() === null) {
            return [self::UNPINNED, 'no pinned fingerprint; run ai:review accept'];
        }

        if ($bound === null) {
            return [self::STALE, 'route not bindable: '.$bindReason];
        }

        $diff = $this->fingerprints->diff($ov->fingerprint(), $this->fingerprints->of($bound));

        if ($diff !== []) {
            return [self::STALE, implode('; ', $diff)];
        }

        $force = $ov->forceEnable();
        if ($force !== null && $force['evidence_digest'] !== $this->digests->of($op)) {
            return [self::STALE, 'evidence digest changed'];
        }

        return [self::FRESH, null];
    }

    /**
     * The ForceGate. Returns why a force cannot apply, or null when every gate passes.
     * (kind = read and "bound" are checked by the caller.)
     *
     * @param  array<string, mixed>  $op
     */
    public function forceRefusal(array $op, string $status, ?string $detail, bool $keyed, bool $allowForced): ?string
    {
        if (($op['has_conflict'] ?? true) !== false) {
            return 'force refused: conflicted';
        }

        $runtime = RuntimeFlags::crossOwnerRefusal($op);
        if ($runtime !== null) {
            return $runtime;
        }

        if ($status !== self::FRESH) {
            return 'override needs review: '.$detail;
        }

        if (! $keyed) {
            return 'force refused: the manifest is not signed (app.key is empty)';
        }

        if (! $allowForced) {
            return 'force refused: tools.allow_forced_reads is off';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $op  kind = read, not excluded
     * @param  ?array{route: mixed, built: array<string, mixed>, binding: array<string, mixed>}  $bound
     * @param  list<string>  $include
     * @return array{skip: ?string, forced: bool, fresh: bool, findings: list<ReviewFinding>}
     */
    public function decide(array $op, Override $ov, ?array $bound, ?string $bindReason, bool $auto, array $include, bool $keyed, bool $allowForced): array
    {
        $slug = (string) $op['slug'];
        [$status, $detail] = $this->status($op, $bound, $bindReason, $ov);
        $fresh = $status === self::FRESH;
        $findings = [];

        if (! $fresh) {
            $findings[] = new ReviewFinding($slug, $status, (string) $detail);
        }

        $out = function (?string $skip, bool $forced = false) use (&$findings, $fresh): array {
            return ['skip' => $skip, 'forced' => $forced, 'fresh' => $fresh, 'findings' => $findings];
        };

        // Applied even when stale: the fail-safe direction.
        if ($ov->enabled() === false) {
            return $out('disabled by review override');
        }

        if ($bound === null) {
            return $out((string) $bindReason);
        }

        $forced = false;

        if (($op['eligibility']['read_ok'] ?? false) === true && ($op['has_conflict'] ?? true) === false) {
            if ($ov->forceEnable() !== null) {
                $findings[] = new ReviewFinding($slug, ReviewFinding::REDUNDANT_FORCE, 'already read_ok on discovered evidence; the force is ignored');
            }
        } elseif ($ov->forceEnable() !== null) {
            $refusal = $this->forceRefusal($op, $status, $detail, $keyed, $allowForced);

            if ($refusal !== null) {
                if (! str_starts_with($refusal, 'override needs review')) {
                    $findings[] = new ReviewFinding($slug, ReviewFinding::FORCE_REFUSED, $refusal);
                }

                return $out($refusal);
            }

            $forced = true;
        } else {
            return $out(($op['eligibility']['read_ok'] ?? false) !== true ? 'not read_ok' : 'conflicted');
        }

        if (! ($auto || $forced || ($fresh && $ov->enabled() === true) || $this->included($slug, $include))) {
            return $out('not in tools.include (auto_enable_reads=false)');
        }

        return $out(null, $forced);
    }

    /**
     * Freshness of a write sign-off: the pinned fingerprint (route, method, body params, schema)
     * and the write digest (authz / ownership / classification evidence, never the tests).
     *
     * @param  array<string, mixed>  $op
     * @param  ?array{route: mixed, built: array<string, mixed>, binding: array<string, mixed>}  $bound
     * @return array{0: string, 1: ?string} [fresh|stale|unpinned, detail]
     */
    public function writeStatus(array $op, ?array $bound, ?string $bindReason, Override $ov): array
    {
        $signoff = $ov->writeSignoff();

        if ($ov->fingerprint() === null || $signoff === null) {
            return [self::UNPINNED, 'no pinned fingerprint; run ai:review accept'];
        }

        if ($bound === null) {
            return [self::STALE, 'route not bindable: '.$bindReason];
        }

        $diff = $this->fingerprints->diff($ov->fingerprint(), $this->fingerprints->of($bound));

        if ($diff !== []) {
            return [self::STALE, implode('; ', $diff)];
        }

        if ($signoff['evidence_digest'] !== $this->digests->ofWrite($op)) {
            return [self::STALE, 'evidence digest changed'];
        }

        return [self::FRESH, null];
    }

    /**
     * ADR 0013 §1 (publish): one kind = write operation that has a write_signoff override.
     * `tools.exclude` and `enabled: false` are decided by the caller.
     *
     * @param  array<string, mixed>  $op
     * @param  ?array{route: mixed, built: array<string, mixed>, binding: array<string, mixed>}  $bound  OperationBinder::bindWrite()
     * @return array{skip: ?string, fresh: bool, findings: list<ReviewFinding>}
     */
    public function decideWrite(array $op, Override $ov, ?array $bound, ?string $bindReason, bool $keyed, bool $allowWrites): array
    {
        $slug = (string) $op['slug'];

        if (! $allowWrites) {
            return ['skip' => 'kind=write', 'fresh' => false, 'findings' => [new ReviewFinding($slug, ReviewFinding::WRITE_REFUSED, 'tools.allow_writes is off')]];
        }

        if (! $keyed) {
            return ['skip' => 'kind=write', 'fresh' => false, 'findings' => [new ReviewFinding($slug, ReviewFinding::WRITE_REFUSED, 'the manifest is not signed (app.key is empty)')]];
        }

        $gate = (new WriteGate)->refusal($op);

        if ($gate !== null) {
            return ['skip' => 'kind=write', 'fresh' => false, 'findings' => [new ReviewFinding($slug, ReviewFinding::WRITE_REFUSED, $gate)]];
        }

        [$status, $detail] = $this->writeStatus($op, $bound, $bindReason, $ov);

        if ($bound === null) {
            return ['skip' => (string) $bindReason, 'fresh' => false, 'findings' => [new ReviewFinding($slug, ReviewFinding::STALE, (string) $detail)]];
        }

        if ($status !== self::FRESH) {
            return ['skip' => 'override needs review: '.$detail, 'fresh' => false, 'findings' => [new ReviewFinding($slug, $status, (string) $detail)]];
        }

        return ['skip' => null, 'fresh' => true, 'findings' => []];
    }

    /**
     * Freshness of a destructive sign-off: the pinned fingerprint, the destructive digest (write evidence plus the
     * soft-delete proof) and the signed model.
     *
     * @param  array<string, mixed>  $op
     * @param  ?array{route: mixed, built: array<string, mixed>, binding: array<string, mixed>}  $bound
     * @return array{0: string, 1: ?string} [fresh|stale|unpinned, detail]
     */
    public function destructiveStatus(array $op, ?array $bound, ?string $bindReason, Override $ov): array
    {
        $signoff = $ov->destructiveSignoff();

        if ($ov->fingerprint() === null || $signoff === null) {
            return [self::UNPINNED, 'no pinned fingerprint; run ai:review accept'];
        }

        if ($bound === null) {
            return [self::STALE, 'route not bindable: '.$bindReason];
        }

        $diff = $this->fingerprints->diff($ov->fingerprint(), $this->fingerprints->of($bound));

        if ($diff !== []) {
            return [self::STALE, implode('; ', $diff)];
        }

        if ($signoff['evidence_digest'] !== $this->digests->ofDestructive($op)) {
            return [self::STALE, 'evidence digest changed'];
        }

        if ($signoff['model'] !== ($op['soft_delete']['model'] ?? null)) {
            return [self::STALE, 'the soft-deleted model changed'];
        }

        return [self::FRESH, null];
    }

    /**
     * ADR 0015 §2 (publish): one kind = destructive operation that has a destructive_signoff override. Every lock
     * must hold, in this order. `tools.exclude` and `enabled: false` are decided by the caller.
     *
     * @param  array<string, mixed>  $op
     * @param  ?array{route: mixed, built: array<string, mixed>, binding: array<string, mixed>}  $bound  OperationBinder::bindDestructive()
     * @return array{skip: ?string, fresh: bool, findings: list<ReviewFinding>}
     */
    public function decideDestructive(array $op, Override $ov, ?array $bound, ?string $bindReason, bool $keyed, bool $allowWrites, bool $allowDestructive, bool $auditEnabled, SoftDeleteProbe $probe): array
    {
        $slug = (string) $op['slug'];
        $refuse = static fn (string $detail): array => ['skip' => 'kind=destructive', 'fresh' => false, 'findings' => [new ReviewFinding($slug, ReviewFinding::DESTRUCTIVE_REFUSED, $detail)]];

        if (! $allowWrites) {
            return $refuse('tools.allow_writes is off');
        }

        if (! $allowDestructive) {
            return $refuse('tools.allow_destructive is off');
        }

        if (! $keyed) {
            return $refuse('the manifest is not signed (app.key is empty)');
        }

        if (! $auditEnabled) {
            return $refuse('audit.enabled is off');
        }

        $gate = (new DestructiveGate)->refusal($op);
        if ($gate !== null) {
            return $refuse($gate);
        }

        [$status, $detail] = $this->destructiveStatus($op, $bound, $bindReason, $ov);

        if ($bound === null) {
            return ['skip' => (string) $bindReason, 'fresh' => false, 'findings' => [new ReviewFinding($slug, ReviewFinding::STALE, (string) $detail)]];
        }

        $probed = $probe->refusal((string) ($op['soft_delete']['model'] ?? ''));
        if ($probed !== null) {
            return $refuse($probed);
        }

        if ($status !== self::FRESH) {
            return ['skip' => 'override needs review: '.$detail, 'fresh' => false, 'findings' => [new ReviewFinding($slug, $status, (string) $detail)]];
        }

        return ['skip' => null, 'fresh' => true, 'findings' => []];
    }

    /**
     * @param  list<string>  $include
     */
    private function included(string $slug, array $include): bool
    {
        foreach ($include as $pattern) {
            if (ManifestPublisher::matches($slug, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
