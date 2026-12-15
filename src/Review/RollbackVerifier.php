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
     * @return array{kept: list<ToolDefinition>, dropped: list<array{slug: string, reason: string}>}
     */
    public function verify(ToolManifest $target, array $report, bool $keyed, bool $allowForced, OverrideSet $overrides, array $toolsConfig): array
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
            $reason = $this->problem($tool, $ops[$tool->slug] ?? null, $keyed, $allowForced, $overrides, $toolsConfig);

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
    private function problem(ToolDefinition $tool, ?array $op, bool $keyed, bool $allowForced, OverrideSet $overrides, array $toolsConfig): ?string
    {
        if ($op === null) {
            return 'the operation is no longer in the discovery report';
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
