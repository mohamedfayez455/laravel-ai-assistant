<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Console;

use Illuminate\Console\Command;
use Illuminate\Routing\Router;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Support\OutputDirectory;
use MohamedFayez\AiAssistant\Support\PackageVersion;
use MohamedFayez\AiAssistant\Tools\ManifestPublisher;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * `php artisan ai:publish-tools` — turn a discovery report into the tool
 * manifest the runtime reads. Only evidence-backed GET reads are published and
 * each is verified against the live router. Nothing is executed.
 */
final class PublishToolsCommand extends Command
{
    protected $signature = 'ai:publish-tools
        {--report= : Discovery report (defaults to <storage.reports_path>/discovery.json)}
        {--output= : Manifest path (defaults to config tools.manifest_path)}
        {--dry-run : Print what would be published without writing}
        {--check : Exit 1 if the regenerated manifest differs from the one on disk (CI)}';

    protected $description = 'Publish the tool manifest (read-only operations) from the discovery report.';

    public function handle(): int
    {
        $reportPath = (string) ($this->option('report') ?: rtrim((string) config('ai-assistant.storage.reports_path'), '/').'/discovery.json');
        $output = (string) ($this->option('output') ?: config('ai-assistant.tools.manifest_path'));

        $json = is_file($reportPath) ? @file_get_contents($reportPath) : false;
        if ($json === false) {
            $this->error('Discovery report not found: '.$reportPath.'. Run ai:discover first.');

            return self::FAILURE;
        }

        $report = json_decode($json, true);
        if (! is_array($report)) {
            $this->error('Discovery report is not valid JSON: '.$reportPath);

            return self::FAILURE;
        }

        $publisher = new ManifestPublisher(
            $this->getLaravel()->make(Router::class),
            (array) config('ai-assistant.tools', []),
            PackageVersion::get(),
            ToolManifest::configuredKey(),
        );

        try {
            $manifest = $publisher->publish($report, $reportPath, hash('sha256', $json), gmdate('Y-m-d\TH:i:s\Z'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(count($manifest->tools).' tool(s) published, '.count($manifest->skipped).' operation(s) skipped.');

        foreach ($manifest->tools as $tool) {
            $this->line('  + '.$tool->name.'  GET '.$tool->binding['uri']);
        }

        if ($this->option('check')) {
            return $this->check($manifest, $output);
        }

        if ($this->option('dry-run')) {
            $this->line('Dry run: nothing written.');

            return self::SUCCESS;
        }

        return $this->write($manifest, $output) ? self::SUCCESS : self::FAILURE;
    }

    private function check(ToolManifest $fresh, string $path): int
    {
        try {
            $current = ToolManifest::load($path, ToolManifest::configuredKey());
        } catch (ManifestInvalid $e) {
            $this->error('Manifest check failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($current->manifestHash !== $fresh->manifestHash || $current->skipped !== $fresh->skipped) {
            $this->error('Manifest is out of date: '.$path.' differs from what ai:publish-tools would generate.');

            return self::FAILURE;
        }

        $this->info('Manifest is up to date.');

        return self::SUCCESS;
    }

    private function write(ToolManifest $manifest, string $path): bool
    {
        $dir = dirname($path);
        $default = $path === (string) config('ai-assistant.tools.manifest_path');

        if (! OutputDirectory::ensure($dir, $default)) {
            $this->error('Could not create manifest directory: '.$dir);

            return false;
        }

        $tmp = $path.'.tmp'.getmypid();

        if (@file_put_contents($tmp, $manifest->toJson()) === false || ! @rename($tmp, $path)) {
            @unlink($tmp);
            $this->error('Could not write manifest: '.$path);

            return false;
        }

        $this->line('  Manifest: '.$path);

        return true;
    }
}
