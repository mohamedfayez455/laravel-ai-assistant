<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Console;

use Illuminate\Console\Command;
use MohamedFayez\AiAssistant\Dynamic\TraceFormat;
use MohamedFayez\AiAssistant\Dynamic\TraceReader;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * `php artisan ai:traces status|clear` — manage the runtime trace files recorded during
 * the host's own tests (ADR 0011). Touches only `trace-*.jsonl` directly in the trace
 * directory; never reads or runs anything else.
 */
final class TracesCommand extends Command
{
    protected $signature = 'ai:traces
        {action : status (list the trace files) or clear (delete them)}
        {--path= : Trace directory (defaults to config dynamic.trace_path)}
        {--json : Print machine-readable JSON (status)}
        {--yes : Skip confirmation (clear)}';

    protected $description = 'List or delete the runtime trace files recorded during your tests.';

    public function handle(): int
    {
        $action = (string) $this->argument('action');

        if (! in_array($action, ['status', 'clear'], true)) {
            $this->error("Unknown action '{$action}'. Use 'status' or 'clear'.");

            return self::FAILURE;
        }

        $dir = rtrim((string) ($this->option('path') ?: config('ai-assistant.dynamic.trace_path', '')), '/');
        if ($dir === '') {
            $this->error('No trace directory: set dynamic.trace_path or pass --path.');

            return self::FAILURE;
        }

        if (! is_dir($dir)) {
            return $this->none($dir, $action);
        }

        if (! is_readable($dir)) {
            $this->error('Trace directory is not readable: '.$this->plain($dir));

            return self::FAILURE;
        }

        return $action === 'status' ? $this->status($dir) : $this->clear($dir);
    }

    private function none(string $dir, string $action): int
    {
        if ($action === 'status' && $this->option('json')) {
            $this->line((string) json_encode(['path' => $dir, 'files' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line('No trace directory at '.$this->plain($dir).' — nothing recorded yet.');
        }

        return self::SUCCESS;
    }

    private function status(string $dir): int
    {
        $set = $this->reader()->read($dir);

        $rows = [];
        foreach ($set->files() as $file) {
            $rows[$file['name']] = [
                'file' => $file['name'], 'bytes' => $file['bytes'], 'status' => 'accepted', 'reason' => null,
                'env' => $file['env'], 'created_at' => $file['created_at'], 'package_version' => $file['package_version'],
                'records' => $file['records'], 'invalid_lines' => $file['invalid_lines'], 'truncated' => $file['truncated'],
            ];
        }
        foreach ($set->rejectedFiles() as $rejected) {
            $rows[$rejected['file']] = [
                'file' => $rejected['file'], 'bytes' => (int) @filesize($dir.'/'.$rejected['file']), 'status' => 'rejected', 'reason' => $rejected['reason'],
                'env' => null, 'created_at' => null, 'package_version' => null, 'records' => null, 'invalid_lines' => null, 'truncated' => null,
            ];
        }
        ksort($rows);
        $rows = array_values($rows);

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'path' => $dir, 'files' => $rows, 'observations' => $set->counts()['observations'], 'traces_sha256' => $set->tracesSha256(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line('Trace directory: '.$this->plain($dir));

        if ($rows === []) {
            $this->line('No trace files. Record some: AI_ASSISTANT_RECORD_TRACES=1 php artisan test');

            return self::SUCCESS;
        }

        $this->table(['File', 'Bytes', 'Status', 'Env', 'Created', 'Package', 'Detail'], array_map(fn (array $r): array => [
            $this->plain($r['file']), $r['bytes'], $r['status'], $this->plain((string) $r['env']), $this->plain((string) $r['created_at']), $this->plain((string) $r['package_version']),
            $r['status'] === 'accepted'
                ? $r['records'].' record(s)'.($r['invalid_lines'] > 0 ? ', '.$r['invalid_lines'].' invalid line(s)' : '').($r['truncated'] ? ', truncated' : '')
                : $this->plain((string) $r['reason']),
        ], $rows));
        $this->line($set->counts()['observations'].' observation(s) in '.count($set->files()).' accepted file(s).');

        return self::SUCCESS;
    }

    private function clear(string $dir): int
    {
        $files = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (TraceFormat::isFileName($name) && is_file($dir.'/'.$name) && ! is_link($dir.'/'.$name)) {
                $files[] = $name;
            }
        }

        if ($files === []) {
            $this->line('No trace files to delete in '.$this->plain($dir).'.');

            return self::SUCCESS;
        }

        if (! $this->option('yes') && ! $this->confirm('Delete '.count($files).' trace file(s) in '.$this->plain($dir).'?', false)) {
            $this->error('Aborted: nothing was deleted (pass --yes to skip the confirmation).');

            return self::FAILURE;
        }

        $failed = 0;
        foreach ($files as $name) {
            if (! @unlink($dir.'/'.$name)) {
                $failed++;
                $this->warn('Could not delete '.$this->plain($name));
            }
        }

        $this->line('Deleted '.(count($files) - $failed).' trace file(s).');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function reader(): TraceReader
    {
        return new TraceReader(
            (int) config('ai-assistant.dynamic.max_file_bytes', 52428800),
            (int) config('ai-assistant.dynamic.max_total_bytes', 268435456),
            (int) config('ai-assistant.dynamic.max_files', 1000),
            array_values(array_map('strval', (array) config('ai-assistant.dynamic.environments', ['testing']))),
        );
    }

    private function plain(string $text): string
    {
        return OutputFormatter::escape((string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $text));
    }
}
