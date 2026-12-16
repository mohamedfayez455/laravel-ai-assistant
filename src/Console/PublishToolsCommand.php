<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Access\Gate;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationStore;
use MohamedFayez\AiAssistant\Confirmation\DestructiveConfig;
use MohamedFayez\AiAssistant\Console\Concerns\ReportsWriteFreshness;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Review\PublishResult;
use MohamedFayez\AiAssistant\Review\ReviewActor;
use MohamedFayez\AiAssistant\Review\ReviewManager;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * `php artisan ai:publish-tools` — turn a discovery report (plus the developer
 * overrides, if any) into the tool manifest the runtime reads. Only
 * evidence-backed GET reads are published (or reads a developer deliberately
 * forced) and each is verified against the live router. Nothing is executed.
 * A thin wrapper over ReviewManager::publish().
 */
final class PublishToolsCommand extends Command
{
    use ReportsWriteFreshness;

    protected $signature = 'ai:publish-tools
        {--report= : Discovery report (defaults to <storage.reports_path>/discovery.json)}
        {--output= : Manifest path (defaults to config tools.manifest_path)}
        {--dry-run : Print what would be published without writing}
        {--check : Exit 1 if the regenerated manifest differs from the one on disk (CI)}
        {--strict : Exit 1 when an override is stale, unpinned, orphaned or ineffective}';

    protected $description = 'Publish the tool manifest (read-only operations) from the discovery report.';

    public function handle(): int
    {
        $reportPath = (string) ($this->option('report') ?: rtrim((string) config('ai-assistant.storage.reports_path'), '/').'/discovery.json');
        $output = (string) ($this->option('output') ?: config('ai-assistant.tools.manifest_path'));
        $check = (bool) $this->option('check');

        $manager = $this->getLaravel()->make(ReviewManager::class);

        try {
            $result = $manager->publish(ReviewActor::cli(), $check || $this->option('dry-run'), $reportPath, $output);
        } catch (InvalidOverrides $e) {
            $this->error('Invalid overrides, nothing was published: '.$e->getMessage());

            return self::FAILURE;
        } catch (ReviewRefused|\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $manifest = $result->manifest;
        $this->info(count($manifest->tools).' tool(s) published, '.count($manifest->skipped).' operation(s) skipped.');

        foreach ($manifest->tools as $tool) {
            $this->line('  + '.$tool->name.'  '.$tool->binding['method'].' '.$tool->binding['uri'].($tool->isForced() ? '  [forced]' : '').($tool->isDestructive() ? '  [DESTRUCTIVE, admin + password]' : ($tool->isWrite() ? '  [write, user confirms]' : '')));
        }

        $this->warnAboutAbility($manifest);
        $this->warnAboutStore($manifest);
        $this->reportWriteFreshness($manifest, $reportPath);

        foreach ($result->findings as $finding) {
            $this->line('  ! '.$finding->status.' '.$finding->slug.': '.$finding->detail);
        }

        $code = $check ? $this->check($result, $output) : $this->report($result, $output);

        if ($code === self::SUCCESS && $this->option('strict') && $result->hasStrictFindings()) {
            $this->error('Strict mode: overrides need review (see the findings above).');

            return self::FAILURE;
        }

        return $code;
    }

    private function warnAboutAbility(ToolManifest $manifest): void
    {
        foreach ($manifest->tools as $tool) {
            if ($tool->isDestructive()) {
                $ability = (new DestructiveConfig((array) config('ai-assistant.destructive', [])))->ability();

                if (! $this->getLaravel()->make(Gate::class)->has($ability)) {
                    $this->warn('  Destructive tools are published but nobody can run them: the Gate ability "'.$ability.'" is not defined.');
                }

                return;
            }
        }
    }

    private function warnAboutStore(ToolManifest $manifest): void
    {
        foreach ($manifest->tools as $tool) {
            if ($tool->isWrite()) {
                $store = $this->getLaravel()->make(ConfirmationStore::class);
                $problem = $store->unusableReason();
                $caveat = $store->warning();

                if ($problem !== null) {
                    $this->warn('  Write tools are published but will stay hidden until the confirmation store is usable: '.$problem.'.');
                } elseif ($caveat !== null) {
                    $this->warn('  Confirmation store: '.$caveat.'.');
                }

                return;
            }
        }
    }

    private function report(PublishResult $result, string $output): int
    {
        $this->diff($result);

        if ($this->option('dry-run')) {
            $this->line('Dry run: nothing written.');

            return self::SUCCESS;
        }

        if ($result->unchanged) {
            $this->info('Manifest unchanged'.($result->version !== null ? ' (v'.$result->version.')' : '').'.');

            return self::SUCCESS;
        }

        $this->line('  Manifest: '.$output);

        if ($result->version !== null) {
            $this->line('  Version: v'.$result->version);
        }

        return self::SUCCESS;
    }

    private function check(PublishResult $result, string $path): int
    {
        try {
            ToolManifest::load($path, ToolManifest::configuredKey());
        } catch (ManifestInvalid $e) {
            $this->error('Manifest check failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! $result->unchanged) {
            $this->error('Manifest is out of date: '.$path.' differs from what ai:publish-tools would generate.');
            $this->diff($result);

            return self::FAILURE;
        }

        $this->info('Manifest is up to date.');

        return self::SUCCESS;
    }

    private function diff(PublishResult $result): void
    {
        $lines = $result->diff->toLines();

        if ($lines !== []) {
            $this->line('Changes:');
            foreach ($lines as $line) {
                $this->line('  '.$line);
            }
        }
    }
}
