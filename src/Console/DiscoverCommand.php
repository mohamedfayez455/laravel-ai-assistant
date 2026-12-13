<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Console;

use Illuminate\Console\Command;
use Illuminate\Routing\Router;
use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\ComposerAutoloadMap;
use MohamedFayez\AiAssistant\Analysis\Contracts\RouteProvider;
use MohamedFayez\AiAssistant\Analysis\Parser\FileParser;
use MohamedFayez\AiAssistant\Analysis\RuntimeRouteProvider;
use MohamedFayez\AiAssistant\Analysis\StaticRouteProvider;
use MohamedFayez\AiAssistant\Discovery\AdapterConfig;
use MohamedFayez\AiAssistant\Discovery\Analyzers\DynamicCorroborationAnalyzer;
use MohamedFayez\AiAssistant\Discovery\Analyzers\TestCoverageAnalyzer;
use MohamedFayez\AiAssistant\Discovery\DiscoveryEngine;
use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Dynamic\TraceReader;
use MohamedFayez\AiAssistant\Dynamic\TraceSet;
use MohamedFayez\AiAssistant\Reporting\CliSummaryRenderer;
use MohamedFayez\AiAssistant\Reporting\JsonReporter;
use MohamedFayez\AiAssistant\Reporting\MarkdownReporter;
use MohamedFayez\AiAssistant\Support\AnalysisCache;
use MohamedFayez\AiAssistant\Support\OutputDirectory;
use MohamedFayez\AiAssistant\Support\PackageVersion;
use Symfony\Component\Console\Formatter\OutputFormatter;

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
        {--source= : Route source: runtime (live route table) or static (parse route files). Defaults to config discovery.route_source}
        {--format=all : Output format: cli, json, markdown, or all}
        {--output= : Directory to write report files into (defaults to config)}
        {--traces= : Directory of runtime trace files recorded during your tests (defaults to config dynamic.trace_path)}
        {--no-traces : Ignore runtime traces: purely static analysis}
        {--fresh : Ignore the analysis cache and re-run from scratch}
        {--no-write : Do not write report files; print to console only}';

    protected $description = 'Discover candidate business operations in this Laravel app (static analysis, read-only).';

    public function handle(): int
    {
        $source = (string) ($this->option('source') ?: config('ai-assistant.discovery.route_source', 'runtime'));

        if (! in_array($source, ['runtime', 'static'], true)) {
            $this->error("Invalid route source '{$source}'. Use 'runtime' or 'static'.");

            return self::FAILURE;
        }

        $format = (string) $this->option('format');
        if (! in_array($format, ['all', 'json', 'markdown', 'cli'], true)) {
            $this->error("Invalid format '{$format}'. Use 'all', 'json', 'markdown' or 'cli'.");

            return self::FAILURE;
        }

        $basePath = $this->resolveBasePath();
        $scanPaths = $this->resolveScanPaths($basePath);

        $this->info('Analyzing: '.$basePath.'  (laravel-ai-assistant '.PackageVersion::get().', routes: '.$source.')');

        $adapters = AdapterConfig::fromArray((array) config('ai-assistant.discovery', []));

        $traces = $this->loadTraces();
        $dynamic = (array) config('ai-assistant.dynamic', []);

        $cache = new AnalysisCache((string) config('ai-assistant.storage.cache_path', $basePath.'/storage/ai-assistant/cache'));
        $cacheEnabled = (bool) config('ai-assistant.storage.cache_enabled', true) && ! $this->option('fresh');
        $fingerprint = $cache->fingerprint(
            // The test-coverage analyzer reads the host app's tests/ directory.
            // routes/ (recursively: Route::bind() / Route::model() declarations there affect ownership) and the tests.
            array_merge($scanPaths, [$basePath.'/routes'], array_map(static fn (string $d): string => $basePath.'/'.$d, TestCoverageAnalyzer::DEFAULT_DIRS)),
            array_merge($this->routeFilePaths($basePath), [$basePath.'/bootstrap/app.php'], array_map(
                static fn (string $f): string => $basePath.'/vendor/composer/'.$f,
                ['installed.json', 'installed.php', 'autoload_psr4.php', 'autoload_classmap.php', 'autoload_namespaces.php', 'autoload_files.php'],
            ), array_map(static fn (string $f): string => str_starts_with($f, '/') ? $f : $basePath.'/'.ltrim($f, '/'), $adapters->dataFiles()), [$basePath.'/composer.json'], (new ComposerAutoloadMap($basePath, new FileParser))->autoloadFiles()),
            implode('|', [
                'package:'.PackageVersion::get(),
                'source:'.$source,
                'base:'.$basePath,
                'ignore_vendor:'.((bool) config('ai-assistant.discovery.ignore_vendor', true) ? '1' : '0'),
                'scan_paths:'.implode(',', array_map('strval', (array) config('ai-assistant.discovery.scan_paths', ['app']))),
                'route_files:'.implode(',', array_map('strval', (array) config('ai-assistant.discovery.route_files', ['routes/web.php', 'routes/api.php']))),
                $adapters->salt(),
                'dynamic:'.md5((string) json_encode([
                    'traces' => $traces !== null,
                    'ignore_write_tables' => array_values((array) ($dynamic['ignore_write_tables'] ?? DynamicCorroborationAnalyzer::DEFAULT_IGNORE_WRITE_TABLES)),
                    'environments' => array_values((array) ($dynamic['environments'] ?? ['testing'])),
                    'limits' => [$dynamic['max_file_bytes'] ?? null, $dynamic['max_total_bytes'] ?? null, $dynamic['max_files'] ?? null, $dynamic['max_observations'] ?? null, $dynamic['max_file_observations'] ?? null],
                    // Only what the reader accepted (content hashes it already computed) plus why the rest was rejected.
                    'accepted' => $traces !== null ? $traces->tracesSha256() : null,
                    'rejected' => $traces !== null ? $traces->rejectedFiles() : [],
                ])),
            ]),
        );

        $result = $cacheEnabled ? $cache->load($fingerprint) : null;

        if ($result !== null) {
            $this->line('  Reusing cached analysis (fingerprint match). Use --fresh to force re-analysis.');
        } else {
            $index = CodebaseIndex::build($basePath, $scanPaths);
            $this->line('  Indexed '.$index->count().' class(es) from '.implode(', ', (array) config('ai-assistant.discovery.scan_paths', ['app'])));

            $provider = $this->routeProvider($basePath, $source);
            $engine = new DiscoveryEngine(
                routeProvider: $provider,
                index: $index,
                basePath: $basePath,
                ignoreVendor: (bool) config('ai-assistant.discovery.ignore_vendor', true),
                adapters: $adapters,
                traces: $traces,
                ignoreWriteTables: array_values(array_map('strval', (array) ($dynamic['ignore_write_tables'] ?? DynamicCorroborationAnalyzer::DEFAULT_IGNORE_WRITE_TABLES))),
            );

            $result = $engine->discover();

            if ($provider instanceof StaticRouteProvider) {
                $result->skippedRoutes = array_merge($result->skippedRoutes, $provider->skipped());
            }

            if ((bool) config('ai-assistant.storage.cache_enabled', true)) {
                $cache->store($fingerprint, $result);
            }
        }

        $this->renderCli($result);

        return $this->writeReports($result) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Reads the runtime trace files, if any. Supplementary evidence: an unreadable directory or a
     * rejected file only warns, and without files the analysis is exactly the static baseline.
     */
    private function loadTraces(): ?TraceSet
    {
        if ($this->option('no-traces')) {
            return null;
        }

        $explicit = trim((string) $this->option('traces'));
        if ($explicit === '' && ! (bool) config('ai-assistant.dynamic.ingest', true)) {
            return null;
        }

        $dir = $explicit !== '' ? $explicit : (string) config('ai-assistant.dynamic.trace_path', '');
        if ($dir === '') {
            return null;
        }

        if ($explicit === '' && ! is_dir($dir)) {
            return null; // The default directory exists only after a recorded test run.
        }

        try {
            $reader = new TraceReader(
                (int) config('ai-assistant.dynamic.max_file_bytes', 52428800),
                (int) config('ai-assistant.dynamic.max_total_bytes', 67108864),
                (int) config('ai-assistant.dynamic.max_files', 1000),
                array_values(array_map('strval', (array) config('ai-assistant.dynamic.environments', ['testing']))),
                (int) config('ai-assistant.dynamic.max_observations', 20000),
                (int) config('ai-assistant.dynamic.max_file_observations', 10000),
            );
            $set = $reader->read(rtrim($dir, '/') ?: '/');
        } catch (\Throwable $e) {
            $this->warn('Could not read runtime traces ('.$this->plain($dir).'): '.$this->plain($e->getMessage()).' — continuing with static analysis only.');

            return null;
        }

        foreach ($set->warnings() as $warning) {
            $this->warn($this->plain($warning));
        }
        foreach ($set->rejectedFiles() as $rejected) {
            $this->warn('Trace file '.$this->plain($rejected['file']).' ignored: '.$this->plain($rejected['reason']));
        }

        return $set->isEmpty() ? null : $set;
    }

    private function plain(string $text): string
    {
        return OutputFormatter::escape((string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $text));
    }

    private function routeProvider(string $basePath, string $source): RouteProvider
    {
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
        $dynamicLine = $renderer->dynamicLine($result);
        if ($dynamicLine !== null) {
            $this->line('  '.OutputFormatter::escape($dynamicLine));
            foreach ($renderer->runtimeFindings($result) as $finding) {
                $this->line('  '.OutputFormatter::escape($finding));
            }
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

    /**
     * @return bool false when a report could not be written
     */
    private function writeReports(DiscoveryResult $result): bool
    {
        $format = (string) $this->option('format');

        if ($this->option('no-write') || $format === 'cli') {
            return true;
        }

        $explicit = (string) $this->option('output');
        $dir = $explicit !== '' ? $explicit : (string) config('ai-assistant.storage.reports_path', getcwd().'/ai-assistant-reports');

        // Only git-ignore directories we create under the default storage path,
        // never a directory the user pointed us at explicitly.
        if (! OutputDirectory::ensure($dir, $explicit === '')) {
            $this->error('Could not create report directory: '.$dir);

            return false;
        }

        $reports = [];
        if (in_array($format, ['all', 'json'], true)) {
            $reports['JSON report'] = [rtrim($dir, '/').'/discovery.json', (new JsonReporter)->render($result)];
        }
        if (in_array($format, ['all', 'markdown'], true)) {
            $reports['Markdown report'] = [rtrim($dir, '/').'/discovery.md', (new MarkdownReporter)->render($result)];
        }

        foreach ($reports as $label => [$path, $contents]) {
            if (@file_put_contents($path, $contents) === false) {
                $this->error("Could not write {$label}: {$path}");

                return false;
            }
            $this->line("  {$label}: {$path}");
        }

        return true;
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

        return array_values(array_map(
            static fn (string $f): string => str_starts_with($f, '/') ? $f : $basePath.'/'.ltrim($f, '/'),
            array_map('strval', $files),
        ));
    }
}
