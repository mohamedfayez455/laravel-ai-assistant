<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use MohamedFayez\AiAssistant\Tools\ManifestPublisher;
use MohamedFayez\AiAssistant\Tools\OperationBinder;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * Re-checks every tool of a historical manifest against the CURRENT discovery
 * report, the live router and the config before it may be restored. A signature
 * only proves it was once published, not that it is still safe.
 */
final class RollbackVerifier
{
    public function __construct(private OperationBinder $binder, private EvidenceDigest $digests, private OverrideMerger $merger, private OperationFingerprint $fingerprints) {}

    /**
     * @param  array<string, mixed>  $report  The current discovery report.
     * @param  array<string, mixed>  $toolsConfig  The CURRENT `ai-assistant.tools` config (exclude, include, auto_enable_reads).
     * @param  bool  $auditEnabled  The CURRENT `ai-assistant.audit.enabled` (a destructive tool survives only while it is on).
     * @param  ?\Closure(string): bool  $suspended  Is the destructive tool of this slug suspended by the runtime sentinel? null = no store to ask.
     * @return array{kept: list<ToolDefinition>, dropped: list<array{slug: string, reason: string}>}
     */
    public function verify(ToolManifest $target, array $report, bool $keyed, bool $allowForced, OverrideSet $overrides, array $toolsConfig, bool $auditEnabled = false, ?SoftDeleteProbe $probe = null, ?\Closure $suspended = null): array
    {
        $ops = [];
        foreach (is_array($report['operations'] ?? null) ? $report['operations'] : [] as $op) {
            if (is_array($op) && is_string($op['slug'] ?? null)) {
                $ops[$op['slug']] = $op;
            }
        }

        $kept = [];
        $dropped = [];

        foreach ($target->tools as $tool) {
            $reason = $this->problem($tool, $ops[$tool->slug] ?? null, $keyed, $allowForced, $overrides, $toolsConfig, $auditEnabled, $probe ?? new SoftDeleteProbe, $suspended);

            if ($reason === null) {
                $kept[] = $tool;
            } else {
                $dropped[] = ['slug' => $tool->slug, 'reason' => $reason];
            }
        }

        return ['kept' => $kept, 'dropped' => $dropped];
    }

    /**
     * @param  ?array<string, mixed>  $op
     * @param  array<string, mixed>  $toolsConfig
     */
    private function problem(ToolDefinition $tool, ?array $op, bool $keyed, bool $allowForced, OverrideSet $overrides, array $toolsConfig, bool $auditEnabled, SoftDeleteProbe $probe, ?\Closure $suspended): ?string
    {
        if ($op === null) {
            return 'the operation is no longer in the discovery report';
        }

        if ($tool->isDestructive()) {
            return $this->destructiveProblem($tool, $op, $keyed, $overrides, $toolsConfig, $auditEnabled, $probe, $suspended);
        }

        if ($tool->isWrite()) {
            return $this->writeProblem($tool, $op, $keyed, $overrides, $toolsConfig);
        }

        if (($op['kind'] ?? null) !== 'read') {
            return 'the operation is now kind='.(is_string($op['kind'] ?? null) ? $op['kind'] : 'unknown');
        }

        if (($op['has_conflict'] ?? true) !== false) {
            return 'the operation now has a discovery conflict';
        }

        if ($tool->isForced()) {
            $runtime = RuntimeFlags::crossOwnerRefusal($op);
            if ($runtime !== null) {
                return $runtime;
            }

            if (! $keyed || ! $allowForced) {
                return 'forced reads are disabled (tools.allow_forced_reads or app.key)';
            }

            if (($tool->review['evidence_digest'] ?? null) !== $this->digests->of($op)) {
                return 'the evidence changed since the force was reviewed';
            }
        } elseif (($op['eligibility']['read_ok'] ?? false) !== true) {
            return 'the operation is no longer read_ok';
        }

        [$bound, $why] = $this->binder->bind($op);

        if ($bound === null) {
            return 'the route is no longer bindable: '.$why;
        }

        // The FULL binding and the input schema (descriptions aside) must be what was signed.
        $signed = $this->fingerprints->of(['route' => null, 'built' => ['schema' => $tool->inputSchema], 'binding' => $tool->binding]);
        $live = $this->fingerprints->of($bound);
        unset($signed['middleware'], $live['middleware']);

        $diff = $this->fingerprints->diff($signed, $live);
        if ($diff !== []) {
            return 'the live route changed: '.implode('; ', $diff);
        }

        $slug = $tool->slug;

        foreach ($this->patterns($toolsConfig, 'exclude') as $pattern) {
            if (ManifestPublisher::matches($slug, $pattern)) {
                return 'excluded by tools.exclude';
            }
        }

        $ov = $overrides->get($slug);
        $ov = $ov !== null && ! $ov->isEmpty() ? $ov : null;

        if ($ov !== null && $ov->enabled() === false) {
            return 'disabled by review override';
        }

        $fresh = $ov !== null && $this->merger->status($op, $bound, null, $ov)[0] === OverrideMerger::FRESH;

        if ($tool->isForced() && ! ($fresh && $ov->forceEnable() !== null && $ov->forceEnable()['evidence_digest'] === ($tool->review['evidence_digest'] ?? null))) {
            return 'the current overrides no longer hold a fresh force_enable for it';
        }

        if (! $tool->isForced() && ! ((bool) ($toolsConfig['auto_enable_reads'] ?? true) || ($fresh && $ov->enabled() === true) || $this->included($slug, $toolsConfig))) {
            return 'not in tools.include (auto_enable_reads=false)';
        }

        return null;
    }

    /**
     * A write tool survives only while everything that let it be published still holds: it is still a
     * kind = write operation, the write gate passes, the CURRENT overrides hold a fresh sign-off with
     * the signed digest, allow_writes and the key are present and the live route is what was signed.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $toolsConfig
     */
    private function writeProblem(ToolDefinition $tool, array $op, bool $keyed, OverrideSet $overrides, array $toolsConfig): ?string
    {
        if (($op['kind'] ?? null) !== 'write') {
            return 'the operation is now kind='.(is_string($op['kind'] ?? null) ? $op['kind'] : 'unknown');
        }

        if (! (bool) ($toolsConfig['allow_writes'] ?? false) || ! $keyed) {
            return 'writes are disabled (tools.allow_writes or app.key)';
        }

        $gate = (new WriteGate)->refusal($op);
        if ($gate !== null) {
            return $gate;
        }

        [$bound, $why] = $this->binder->bindWrite($op);

        if ($bound === null) {
            return 'the route is no longer bindable: '.$why;
        }

        $signed = $this->fingerprints->of(['route' => null, 'built' => ['schema' => $tool->inputSchema], 'binding' => $tool->binding]);
        $live = $this->fingerprints->of($bound);
        unset($signed['middleware'], $live['middleware']);

        $diff = $this->fingerprints->diff($signed, $live);
        if ($diff !== []) {
            return 'the live route changed: '.implode('; ', $diff);
        }

        foreach ($this->patterns($toolsConfig, 'exclude') as $pattern) {
            if (ManifestPublisher::matches($tool->slug, $pattern)) {
                return 'excluded by tools.exclude';
            }
        }

        $ov = $overrides->get($tool->slug);

        if ($ov !== null && $ov->enabled() === false) {
            return 'disabled by review override';
        }

        $signoff = $ov !== null ? $ov->writeSignoff() : null;

        if ($signoff === null || $this->merger->writeStatus($op, $bound, null, $ov)[0] !== OverrideMerger::FRESH) {
            return 'the current overrides no longer hold a fresh write sign-off for it';
        }

        if ($signoff['evidence_digest'] !== ($tool->review['write_signoff']['evidence_digest'] ?? null)) {
            return 'the write sign-off was renewed since this version was published';
        }

        return null;
    }

    /**
     * A destructive tool survives only while everything that let it be published still holds (ADR 0015 §2): the
     * operation is still kind = destructive, the destructive gate and the soft-delete probe pass, the CURRENT overrides
     * hold a fresh sign-off with the signed digest and model, both switches, the key and audit are on and the live
     * route is what was signed.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $toolsConfig
     */
    private function destructiveProblem(ToolDefinition $tool, array $op, bool $keyed, OverrideSet $overrides, array $toolsConfig, bool $auditEnabled, SoftDeleteProbe $probe, ?\Closure $suspended): ?string
    {
        if (($op['kind'] ?? null) !== 'destructive') {
            return 'the operation is now kind='.(is_string($op['kind'] ?? null) ? $op['kind'] : 'unknown');
        }

        if (! (bool) ($toolsConfig['allow_writes'] ?? false) || ! (bool) ($toolsConfig['allow_destructive'] ?? false) || ! $keyed || ! $auditEnabled) {
            return 'destructive tools are disabled (tools.allow_writes, tools.allow_destructive, app.key or audit.enabled)';
        }

        // A runtime violation (the delete sentinel) suspends the tool until a developer signs it off again.
        if ($suspended !== null && $suspended($tool->slug)) {
            return 'the tool is suspended after a runtime violation (ai:review enable --reason --destructive clears it)';
        }

        $gate = (new DestructiveGate)->refusal($op);
        if ($gate !== null) {
            return $gate;
        }

        $probed = $probe->refusal((string) ($op['soft_delete']['model'] ?? ''));
        if ($probed !== null) {
            return $probed;
        }

        [$bound, $why] = $this->binder->bindDestructive($op);

        if ($bound === null) {
            return 'the route is no longer bindable: '.$why;
        }

        $signed = $this->fingerprints->of(['route' => null, 'built' => ['schema' => $tool->inputSchema], 'binding' => $tool->binding]);
        $live = $this->fingerprints->of($bound);
        unset($signed['middleware'], $live['middleware']);

        $diff = $this->fingerprints->diff($signed, $live);
        if ($diff !== []) {
            return 'the live route changed: '.implode('; ', $diff);
        }

        if (($tool->binding['soft_delete'] ?? null) !== ($bound['binding']['soft_delete'] ?? null)) {
            return 'the soft-delete binding changed since this version was published';
        }

        foreach ($this->patterns($toolsConfig, 'exclude') as $pattern) {
            if (ManifestPublisher::matches($tool->slug, $pattern)) {
                return 'excluded by tools.exclude';
            }
        }

        $ov = $overrides->get($tool->slug);

        if ($ov !== null && $ov->enabled() === false) {
            return 'disabled by review override';
        }

        $signoff = $ov !== null ? $ov->destructiveSignoff() : null;

        if ($signoff === null || $this->merger->destructiveStatus($op, $bound, null, $ov)[0] !== OverrideMerger::FRESH) {
            return 'the current overrides no longer hold a fresh destructive sign-off for it';
        }

        $published = $tool->review['destructive_signoff'] ?? [];

        if ($signoff['evidence_digest'] !== ($published['evidence_digest'] ?? null) || $signoff['model'] !== ($published['model'] ?? null)) {
            return 'the destructive sign-off was renewed since this version was published';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function patterns(array $config, string $key): array
    {
        $value = $config[$key] ?? [];

        return is_array($value) ? array_values(array_filter(array_map('strval', $value), static fn (string $p): bool => $p !== '')) : [];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function included(string $slug, array $config): bool
    {
        foreach ($this->patterns($config, 'include') as $pattern) {
            if (ManifestPublisher::matches($slug, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
