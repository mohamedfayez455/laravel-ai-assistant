<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests;

use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Review\EvidenceDigest;
use MohamedFayez\AiAssistant\Review\OperationFingerprint;
use MohamedFayez\AiAssistant\Review\ReviewActor;
use MohamedFayez\AiAssistant\Review\ReviewManager;
use MohamedFayez\AiAssistant\Tools\OperationBinder;

/**
 * GatewayShop (really discovered and published in setUp = v1) plus helpers to
 * hand-edit the discovery report and overrides.json, so each trap can be set up
 * deterministically.
 */
abstract class ReviewTestCase extends GatewayShopTestCase
{
    protected function reportPath(): string
    {
        return $this->dir.'/discovery.json';
    }

    protected function manifestPath(): string
    {
        return $this->dir.'/tools/manifest.json';
    }

    protected function overridesPath(): string
    {
        return $this->dir.'/overrides.json';
    }

    /**
     * @return array<string, mixed>
     */
    protected function report(): array
    {
        return json_decode((string) file_get_contents($this->reportPath()), true);
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $change  receives and returns one operation
     */
    protected function editOp(string $slug, callable $change): void
    {
        $report = $this->report();

        foreach ($report['operations'] as $i => $op) {
            if ($op['slug'] === $slug) {
                $report['operations'][$i] = $change($op);
            }
        }

        file_put_contents($this->reportPath(), json_encode($report));
    }

    /**
     * @return array<string, mixed>
     */
    protected function op(string $slug): array
    {
        foreach ($this->report()['operations'] as $op) {
            if ($op['slug'] === $slug) {
                return $op;
            }
        }

        self::fail('No operation '.$slug);
    }

    /**
     * @param  array<string, array<string, mixed>>  $overrides
     */
    protected function writeOverrides(array $overrides): void
    {
        file_put_contents($this->overridesPath(), json_encode(['schema_version' => 1, 'overrides' => $overrides], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, mixed>
     */
    protected function fp(string $slug): array
    {
        [$bound] = (new OperationBinder($this->app['router']))->bind($this->op($slug));
        self::assertNotNull($bound, $slug.' must bind');

        return (new OperationFingerprint)->of($bound);
    }

    protected function digest(string $slug): string
    {
        return (new EvidenceDigest)->of($this->op($slug));
    }

    /**
     * A fresh override for a forced read of `order.everyone` (a read with no ownership evidence).
     *
     * @return array<string, mixed>
     */
    protected function forceOverride(string $slug = 'order.everyone'): array
    {
        return [
            'force_enable' => ['reason' => 'Rows are tenant-scoped by a global scope the analyzer cannot see.', 'evidence_digest' => $this->digest($slug)],
            'fingerprint' => $this->fp($slug),
        ];
    }

    protected function publish(array $options = []): int
    {
        return Artisan::call('ai:publish-tools', $options);
    }

    protected function review(string $action, ?string $target = null, array $options = []): int
    {
        return Artisan::call('ai:review', ['action' => $action] + ($target !== null ? ['target' => $target] : []) + $options);
    }

    /**
     * @return array<string, mixed>
     */
    protected function manifestArray(): array
    {
        return json_decode((string) file_get_contents($this->manifestPath()), true);
    }

    /**
     * @return array<string, array<string, mixed>> slug => tool
     */
    protected function toolsBySlug(): array
    {
        return array_column($this->manifestArray()['tools'], null, 'slug');
    }

    /**
     * @return array<string, string> slug => reason
     */
    protected function skipped(): array
    {
        return array_column($this->manifestArray()['skipped'], 'reason', 'slug');
    }

    /**
     * What a publish would report now (findings are only stored in the manifest when it changes).
     *
     * @return array<string, array<string, mixed>> slug => finding
     */
    protected function findingsNow(): array
    {
        $out = [];
        foreach ($this->manager()->publish($this->actor(), true)->findings as $finding) {
            $out[$finding->slug] = $finding->toArray();
        }

        return $out;
    }

    protected function manager(): ReviewManager
    {
        return $this->app->make(ReviewManager::class);
    }

    protected function actor(): ReviewActor
    {
        return ReviewActor::system('tester');
    }

    protected function historyDir(): string
    {
        return $this->dir.'/tools/history';
    }

    /**
     * @return list<string>
     */
    protected function historyFiles(): array
    {
        return array_map('basename', glob($this->historyDir().'/v*.json') ?: []);
    }
}
