<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Console\Concerns;

use MohamedFayez\AiAssistant\Review\ReportFreshness;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * For commands that publish a manifest: when it holds a write, say which discovery report its write evidence came
 * from (age, sha256) and warn when that report may be stale (ADR 0013, threat model: stale evidence).
 */
trait ReportsWriteFreshness
{
    protected function reportWriteFreshness(ToolManifest $manifest, string $reportPath): void
    {
        $writes = false;
        foreach ($manifest->tools as $tool) {
            $writes = $writes || $tool->isWrite();
        }

        if (! $writes) {
            return;
        }

        $config = $this->getLaravel()['config'];
        $base = is_string($b = $config->get('ai-assistant.discovery.base_path')) && $b !== '' ? $b : base_path();
        $roots = array_map(static fn ($p): string => rtrim($base, '/').'/'.trim((string) $p, '/'), (array) $config->get('ai-assistant.discovery.scan_paths', ['app']));
        $limit = max(0, (int) $config->get('ai-assistant.tools.write_report_max_age_hours', 168)) * 3600;

        $info = (new ReportFreshness($reportPath, $roots, $limit))->assess(time());

        if ($info === null) {
            $this->warn('  Write evidence: the discovery report ('.$reportPath.') cannot be read.');

            return;
        }

        $this->line('  Write evidence: discovery report generated_at='.($info['generated_at'] ?? 'unknown')
            .($info['age_seconds'] !== null ? ' (age '.ReportFreshness::human($info['age_seconds']).')' : '')
            .', sha256='.$info['sha256']);

        foreach ($info['warnings'] as $warning) {
            $this->warn('  Warning: '.$warning.'.');
        }
    }
}
