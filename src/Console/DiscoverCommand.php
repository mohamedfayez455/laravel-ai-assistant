<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Console;

use Illuminate\Console\Command;
use Illuminate\Routing\Router;
use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Contracts\RouteProvider;
use MohamedFayez\AiAssistant\Analysis\RuntimeRouteProvider;
use MohamedFayez\AiAssistant\Analysis\StaticRouteProvider;
use MohamedFayez\AiAssistant\Discovery\DiscoveryEngine;
use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Reporting\CliSummaryRenderer;
use MohamedFayez\AiAssistant\Reporting\JsonReporter;
use MohamedFayez\AiAssistant\Reporting\MarkdownReporter;
use MohamedFayez\AiAssistant\Support\AnalysisCache;
use MohamedFayez\AiAssistant\Support\OutputDirectory;

/**
 * `php artisan ai:discover` — analyze the current application and emit a
 * Business Operation discovery report (JSON + Markdown + CLI summary).
 *
 * This command only reads. It never executes business operations and never
 * modifies host source code.
 */
final class DiscoverCommand extends Command
{
    protected $signature = 'ai:discover
        {--path= : Base path of the app to analyze (defaults to the host app base path)}
        {--source=runtime : Route source: runtime (live route table) or static (parse route files)}
        {--format=all : Output format: cli, json, markdown, or all}
        {--output= : Directory to write report files into (defaults to config)}
        {--fresh : Ignore the analysis cache and re-run from scratch}
        {--no-write : Do not write report files; print to console only}';

    protected $description = 'Discover candidate business operations in this Laravel app (static analysis, read-only).';

    public function handle(): int
    {
        $basePath = $this->resolveBasePath();
        $scanPaths = $this->resolveScanPaths($basePath);

        $this->info('Analyzing: '.$basePath);

        $cache = new AnalysisCache((string) config('ai-assistant.storage.cache_path', $basePath.'/storage/ai-assistant/cache'));
        $cacheEnabled = (bool) config('ai-assistant.storage.cache_enabled', true) && ! $this->option('fresh');
        $fingerprint = $cache->fingerprint($scanPaths, $this->routeFilePaths($basePath));

        $result = $cacheEnabled ? $cache->load($fingerprint) : null;

        if ($result !== null) {
            $this->line('  Reusing cached analysis (fingerprint match). Use --fresh to force re-analysis.');
        } else {
            $index = CodebaseIndex::build($basePath, $scanPaths);
            $this->line('  Indexed '.$index->count().' class(es) from '.implode(', ', (array) config('ai-assistant.discovery.scan_paths', ['app'])));

            $engine = new DiscoveryEngine(
                routeProvider: $this->routeProvider($basePath),
                index: $index,
                basePath: $basePath,
                ignoreVendor: (bool) config('ai-assistant.discovery.ignore_vendor', true),
            );

            $result = $engine->discover();

            if ((bool) config('ai-assistant.storage.cache_enabled', true)) {
                $cache->store($fingerprint, $result);
            }
        }

        $this->renderCli($result);
        $this->writeReports($result);

        return self::SUCCESS;
    }

    private function routeProvider(string $basePath): RouteProvider
    {
        $source = (string) $this->option('source');

        if ($source === 'static') {
            $files = (array) config('ai-assistant.discovery.route_files', ['routes/web.php', 'routes/api.php']);

            return new StaticRouteProvider($basePath, $files);
        }

        /** @var Router $router */
        $router = $this->getLaravel()->make(Router::class);

        return new RuntimeRouteProvider($router);
    }

    private function renderCli(DiscoveryResult $result): void
    {
        $renderer = new CliSummaryRenderer;

        $this->newLine();
        foreach ($renderer->headline($result) as $line) {
            $this->line('  '.$line);
        }
        $this->newLine();

        if ($result->operations !== []) {
            $this->table(
                ['Operation', 'Kind', 'Completeness', 'Read-ok', 'Conflict'],
                $renderer->rows($result),
            );
        } else {
            $this->warn('No candidate operations found. Check scan paths and that routes map to controllers in those paths.');
        }
    }

    private function writeReports(DiscoveryResult $result): void
    {
        if ($this->option('no-write')) {
            return;
        }

        $format = (string) $this->option('format');
        $explicit = (string) $this->option('output');
        $dir = $explicit !== '' ? $explicit : (string) config('ai-assistant.storage.reports_path', getcwd().'/ai-assistant-reports');

        // Only git-ignore directories we create under the default storage path,
        // never a directory the user pointed us at explicitly.
        if (! OutputDirectory::ensure($dir, $explicit === '')) {
            $this->error('Could not create report directory: '.$dir);

            return;
        }

        if (in_array($format, ['all', 'json'], true)) {
            $path = rtrim($dir, '/').'/discovery.json';
            file_put_contents($path, (new JsonReporter)->render($result));
            $this->line('  JSON report: '.$path);
        }

        if (in_array($format, ['all', 'markdown'], true)) {
            $path = rtrim($dir, '/').'/discovery.md';
            file_put_contents($path, (new MarkdownReporter)->render($result));
            $this->line('  Markdown report: '.$path);
        }
    }

    private function resolveBasePath(): string
    {
        $path = $this->option('path')
            ?: config('ai-assistant.discovery.base_path')
            ?: $this->getLaravel()->basePath();

        return rtrim((string) $path, '/');
    }

    /**
     * @return list<string>
     */
    private function resolveScanPaths(string $basePath): array
    {
        $paths = (array) config('ai-assistant.discovery.scan_paths', ['app']);
        $resolved = [];

        foreach ($paths as $relative) {
            $resolved[] = str_starts_with((string) $relative, '/')
                ? (string) $relative
                : $basePath.'/'.ltrim((string) $relative, '/');
        }

        return $resolved;
    }

    /**
     * @return list<string>
     */
    private function routeFilePaths(string $basePath): array
    {
        $files = (array) config('ai-assistant.discovery.route_files', ['routes/web.php', 'routes/api.php']);

        return array_map(
            static fn (string $f): string => str_starts_with($f, '/') ? $f : $basePath.'/'.ltrim($f, '/'),
            array_map('strval', $files),
        );
    }
}
