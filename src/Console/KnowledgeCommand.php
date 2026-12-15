<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\InvalidKnowledgeConfig;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\KnowledgeUnavailable;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\TenantUnresolved;
use MohamedFayez\AiAssistant\Knowledge\IndexReport;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeManager;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeResults;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeStatus;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php artisan ai:knowledge index|status|search|clear` (ADR 0012 section 2.6). A thin wrapper over
 * KnowledgeManager. Exit codes are 0 and 1 only. `--tenant` and `--all-audiences` are operator
 * tools and exist only here; the chat tool and the HTTP route have no equivalent.
 */
final class KnowledgeCommand extends Command
{
    protected $signature = 'ai:knowledge
        {action=status : index|status|search|clear}
        {query? : Search text (search)}
        {--rebuild : index: rebuild every partition}
        {--check : index/status: write nothing; exit 1 if any partition is missing or stale}
        {--strict : index: exit 1 if any document was skipped}
        {--tenant= : search/clear: tenant key}
        {--user= : search: evaluate audiences as this user id}
        {--guard= : search: guard of --user (default guard)}
        {--all-audiences : search: ignore audience rules (debugging, CLI only)}
        {--limit= : search: max results}
        {--json : Print machine-readable JSON}';

    protected $description = 'Index, inspect, search or clear the knowledge base (documents the assistant can cite).';

    public function handle(): int
    {
        $action = (string) $this->argument('action');

        if (! in_array($action, ['index', 'status', 'search', 'clear'], true)) {
            $this->error('Unknown action '.$this->plain($action)." (use 'index', 'status', 'search' or 'clear').");

            return self::FAILURE;
        }

        $manager = $this->getLaravel()->make(KnowledgeManager::class);

        try {
            switch ($action) {
                case 'index':
                    return $this->index($manager);
                case 'status':
                    return $this->status($manager);
                case 'search':
                    return $this->search($manager);
                default:
                    return $this->clear($manager);
            }
        } catch (InvalidKnowledgeConfig|KnowledgeUnavailable|TenantUnresolved|\InvalidArgumentException $e) {
            $this->error($this->plain($e->getMessage()));

            return self::FAILURE;
        }
    }

    private function index(KnowledgeManager $manager): int
    {
        $check = (bool) $this->option('check');
        $report = $manager->index((bool) $this->option('rebuild'), $check);
        $drift = $check && ($report->unchanged() !== count($report->partitions) || $report->removed !== []);

        if ($this->option('json')) {
            $this->json($report->toArray());
        } else {
            $this->printReport($report, $check);
        }

        if ($drift) {
            $this->error('The knowledge index is missing or stale: run ai:knowledge index.');

            return self::FAILURE;
        }

        if ($this->option('strict') && $report->skipped !== []) {
            $this->error(count($report->skipped).' document(s) were skipped (--strict).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function printReport(IndexReport $report, bool $check): void
    {
        $this->line($check ? 'Checked the knowledge index (nothing was written).' : 'Knowledge index written.');

        if ($report->partitions === []) {
            $this->line('No documents were indexed.');
        } else {
            $this->table(['Partition', 'Tenant', 'Status', 'Documents', 'Chunks'], array_map(fn (array $p): array => [
                $this->plain($p['file']), $p['tenant'] === null ? 'shared' : $this->plain($p['tenant']), $p['status'], $p['documents'], $p['chunks'],
            ], $report->partitions));
        }

        foreach ($report->removed as $file) {
            $this->line(($check ? 'Would remove ' : 'Removed ').$this->plain($file));
        }

        $this->printSkipped($report->skipped);

        foreach ($report->warnings as $warning) {
            $this->warn($this->plain($warning));
        }
    }

    private function status(KnowledgeManager $manager): int
    {
        $status = $manager->status();

        if ($this->option('json')) {
            $this->json($status->toArray());
        } else {
            $this->printStatus($status);
        }

        if ($this->option('check') && ! $status->healthy()) {
            $this->error('The knowledge index is missing, stale or tampered: run ai:knowledge index.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function printStatus(KnowledgeStatus $status): void
    {
        $this->line('Knowledge: '.($status->enabled ? 'enabled' : 'disabled (set AI_ASSISTANT_KNOWLEDGE=1 to enable it in chat)'));

        foreach ($status->sources as $source) {
            $this->line('Source: '.$this->plain($source));
        }

        if ($status->partitions === []) {
            $this->line('No index found: run ai:knowledge index.');
        } else {
            $this->table(['Partition', 'Tenant', 'State', 'Documents', 'Chunks', 'Bytes', 'Generated'], array_map(fn (array $p): array => [
                $this->plain($p['file']),
                $p['tenant'] === null ? 'shared' : $this->plain($p['tenant']),
                $p['state'] === 'ok' ? 'ok' : $p['state'].($p['detail'] !== '' ? ' ('.$this->plain($p['detail']).')' : ''),
                $p['documents'], $p['chunks'], $p['bytes'], $this->plain((string) $p['generated_at']),
            ], $status->partitions));

            if (! $status->healthy()) {
                $this->line('Some partitions are stale or tampered: run ai:knowledge index.');
            }
        }

        $this->printSkipped($status->skipped);

        foreach ($status->warnings as $warning) {
            $this->warn($this->plain($warning));
        }
    }

    /**
     * @param  list<array{path: string, reason: string}>  $skipped
     */
    private function printSkipped(array $skipped): void
    {
        if ($skipped === []) {
            return;
        }

        $this->line(count($skipped).' document(s) skipped:');

        foreach ($skipped as $skip) {
            $this->line('  - '.$this->plain($skip['path']).'  ['.$this->plain($skip['reason']).']');
        }
    }

    private function search(KnowledgeManager $manager): int
    {
        $query = (string) ($this->argument('query') ?? '');

        if (trim($query) === '') {
            $this->error('Pass the search text: ai:knowledge search "your question".');

            return self::FAILURE;
        }

        if (! mb_check_encoding($query, 'UTF-8')) {
            $this->error('The query must be valid UTF-8.');

            return self::FAILURE;
        }

        $limit = null;
        if ($this->option('limit') !== null && $this->option('limit') !== '') {
            $raw = (string) $this->option('limit');

            if (preg_match('/^[0-9]{1,6}\z/D', $raw) !== 1 || (int) $raw < 1) {
                $this->error('--limit must be a positive integer.');

                return self::FAILURE;
            }

            $limit = (int) $raw;
        }

        $tenant = $this->option('tenant') !== null && $this->option('tenant') !== '' ? (string) $this->option('tenant') : null;
        $guard = $this->option('guard') !== null && $this->option('guard') !== '' ? (string) $this->option('guard') : null;
        $ctx = null;

        if ($this->option('user') !== null && $this->option('user') !== '') {
            $user = $this->user((string) $this->option('user'), $guard);

            if ($user === null) {
                return self::FAILURE;
            }

            // The operator named (or defaulted to) the guard the user was looked up on: say so explicitly.
            $ctx = GuardAuthContext::for($user, $guard ?? (string) config('auth.defaults.guard'));

            if ($tenant === null) {
                // As in chat: the host's resolver decides the tenant of this user.
                try {
                    $tenant = $this->getLaravel()->make(TenantResolver::class)->resolve($ctx);
                } catch (\Throwable) {
                    throw new TenantUnresolved('The tenant of this user could not be resolved.');
                }

                if ($tenant !== null && ! TenantKey::isValid($tenant)) {
                    throw new TenantUnresolved('The resolved tenant key is invalid.');
                }
            }
        }

        $results = $manager->searchAsOperator($query, $tenant, $ctx, (bool) $this->option('all-audiences'), $limit);

        if ($this->option('json')) {
            $this->json($this->resultsArray($results));

            return self::SUCCESS;
        }

        $this->printResults($results);

        return self::SUCCESS;
    }

    /**
     * @return ?Authenticatable null after printing the error
     */
    private function user(string $id, ?string $guard)
    {
        $name = $guard ?? (string) config('auth.defaults.guard');
        $provider = config('auth.guards.'.$name.'.provider');

        if (! is_string($provider) || $provider === '') {
            $this->error('Guard '.$this->plain($name).' has no user provider, so --user cannot be looked up. Use a guard with a provider (--guard) or search without --user.');

            return null;
        }

        try {
            $user = Auth::createUserProvider($provider)?->retrieveById($id);
        } catch (\Throwable) {
            $user = null;
        }

        if ($user === null) {
            $this->error('No user with id '.$this->plain($id).' for guard '.$this->plain($name).'.');
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function resultsArray(KnowledgeResults $results): array
    {
        $out = [];

        foreach ($results->hits as $i => $hit) {
            $out[] = [
                'ref' => $results->refs()[$i], 'score' => round($hit->score, 6), 'source' => $hit->source, 'title' => $hit->title,
                'heading' => $hit->heading, 'chunk_id' => $hit->chunkId, 'partition' => $hit->partition, 'text' => $results->snippets[$i],
            ];
        }

        $array = ['results' => $out];

        if ($results->note !== null) {
            $array['note'] = $results->note;
        }

        return $array;
    }

    private function printResults(KnowledgeResults $results): void
    {
        if ($results->isEmpty()) {
            $this->line($results->note ?? 'No results.');

            return;
        }

        foreach ($results->hits as $i => $hit) {
            $this->line(sprintf('[%s] %.3f  %s  %s', $results->refs()[$i], $hit->score, $this->plain($hit->source), $this->plain($hit->heading)));
            $this->line('    '.$this->plain($results->snippets[$i]));
        }
    }

    private function clear(KnowledgeManager $manager): int
    {
        $tenant = $this->option('tenant') !== null && $this->option('tenant') !== '' ? (string) $this->option('tenant') : null;
        $removed = $manager->clear($tenant);

        if ($this->option('json')) {
            $this->json(['removed' => $removed]);
        } else {
            $this->line('Removed '.$removed.' partition file(s).');
        }

        return self::SUCCESS;
    }

    /**
     * Raw output: the formatter must not interpret document text such as `<error>` inside JSON.
     *
     * @param  array<string, mixed>  $data
     */
    private function json(array $data): void
    {
        $this->getOutput()->writeln(
            (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            OutputInterface::OUTPUT_RAW,
        );
    }

    /**
     * Document-derived text for the terminal: control characters (including escape sequences) become
     * spaces and formatter tags are escaped so a document cannot restyle or spoof the output.
     */
    private function plain(string $text): string
    {
        return OutputFormatter::escape((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
    }
}
