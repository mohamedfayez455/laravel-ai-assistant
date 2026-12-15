<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Ingest;

use MohamedFayez\AiAssistant\Knowledge\Exceptions\DocumentSkipped;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\InvalidKnowledgeConfig;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\KnowledgeUnavailable;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\PartitionRefused;
use MohamedFayez\AiAssistant\Knowledge\Index\Catalog;
use MohamedFayez\AiAssistant\Knowledge\Index\PartitionStore;
use MohamedFayez\AiAssistant\Knowledge\Index\PartitionWriter;
use MohamedFayez\AiAssistant\Knowledge\IndexReport;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeConfig;
use MohamedFayez\AiAssistant\Knowledge\Search\Audience;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Support\AtomicFile;
use MohamedFayez\AiAssistant\Support\FileLock;
use MohamedFayez\AiAssistant\Support\OutputDirectory;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;

/**
 * `ai:knowledge index` (ADR 0012 §2.5): under a lock, scan, parse, group by partition and rebuild
 * only the partitions whose inputs changed. Partitions are written atomically; partition files that
 * nothing feeds any more are deleted.
 */
final class Ingestor
{
    private const MAX_ABILITIES = 32;

    public function __construct(
        private KnowledgeConfig $config,
        private SourceScanner $scanner,
        private DocumentParser $parser,
        private PartitionWriter $writer,
        private PartitionStore $store,
        private Catalog $catalog,
        private FileLock $lock,
        private string $packageVersion,
    ) {}

    /**
     * @throws InvalidKnowledgeConfig unsafe or missing source path
     * @throws KnowledgeUnavailable lock timeout or write failure
     */
    public function index(bool $rebuild = false, bool $check = false): IndexReport
    {
        if ($check) {
            // Read-only: nothing is created, written or deleted, so no lock either.
            return $this->run($rebuild, true);
        }

        if (! OutputDirectory::ensure($this->store->directory(), true)) {
            throw new KnowledgeUnavailable('Could not create the knowledge index directory: '.$this->store->directory());
        }

        try {
            return $this->lock->run(fn (): IndexReport => $this->run($rebuild, false));
        } catch (ReviewRefused) {
            throw new KnowledgeUnavailable('Could not take the knowledge index lock (another index run may be in progress); try again.');
        }
    }

    private function run(bool $rebuild, bool $check): IndexReport
    {
        $scan = $this->scanner->scan();
        $skipped = $scan->skipped;
        $warnings = [];

        // Pass 1: classify every file, keeping metadata only (memory stays bounded).
        /** @var array<string, list<array{file: SourceFile, chunks: int, abilities: list<string>}>> $groups */
        $groups = [];
        $tenants = [];

        foreach ($scan->files as $file) {
            try {
                $document = $this->parser->parse($file, $file->contents());
            } catch (DocumentSkipped $e) {
                $skipped[] = ['path' => $file->displayPath, 'reason' => $e->reason];

                continue;
            }

            $name = TenantKey::partitionName($document->tenant);
            $tenants[$name] = $document->tenant;
            $groups[$name][] = ['file' => $file, 'chunks' => count($document->chunks), 'abilities' => Audience::abilities($document->audience)];
        }

        ksort($groups, SORT_STRING);

        $partitions = [];
        $kept = [];
        $generatedAt = date('c');

        foreach ($groups as $name => $entries) {
            $name = (string) $name;
            $tenant = $tenants[$name];
            $included = $this->applyCaps($name, $entries, $skipped, $warnings);

            if ($included === []) {
                continue;
            }

            $files = array_map(static fn (array $e): SourceFile => $e['file'], $included);
            $fingerprint = PartitionWriter::inputFingerprint($tenant, array_map(static fn (SourceFile $f): array => ['path' => $f->path, 'sha256' => $f->sha256], $files));

            $existing = null;
            try {
                $existing = $this->store->load($tenant);
            } catch (PartitionRefused|KnowledgeUnavailable) {
                // Stale or tampered: rebuilt below.
            }

            if (! $rebuild && $existing !== null && $existing->inputFingerprint() === $fingerprint) {
                $counts = (array) ($existing->header()['counts'] ?? []);
                $partitions[] = $this->entry($tenant, $name, 'unchanged', $counts, $fingerprint);
                $kept[$name.'.kbi'] = true;

                continue;
            }

            if ($check) {
                // Drift: report it without building or writing anything.
                $partitions[] = $this->entry($tenant, $name, $this->store->exists($tenant) ? 'stale' : 'missing', [], $fingerprint);
                $kept[$name.'.kbi'] = true;

                continue;
            }

            $documents = [];
            foreach ($files as $file) {
                try {
                    $documents[] = $this->parser->parse($file, $file->contents());
                } catch (DocumentSkipped $e) {
                    $skipped[] = ['path' => $file->displayPath, 'reason' => $e->reason];
                }
            }

            if ($documents === []) {
                continue;
            }

            $fingerprint = PartitionWriter::inputFingerprint($tenant, array_map(static fn (Document $d): array => ['path' => $d->path, 'sha256' => $d->sha256], $documents));
            $bytes = $this->writer->build($tenant, $documents, $fingerprint, $generatedAt);

            if (! AtomicFile::put($this->store->path($tenant), $bytes)) {
                throw new KnowledgeUnavailable('Could not write the knowledge partition '.$name.'.kbi.');
            }

            $header = (array) json_decode((string) strstr($bytes, "\n", true), true);
            $partitions[] = $this->entry($tenant, $name, 'rebuilt', (array) ($header['counts'] ?? []), $fingerprint);
            $kept[$name.'.kbi'] = true;
        }

        $removed = [];
        foreach ($this->store->files() as $file) {
            if (! isset($kept[$file])) {
                if (! $check && ! @unlink(rtrim($this->store->directory(), '/').'/'.$file)) {
                    throw new KnowledgeUnavailable('Could not delete the orphaned partition '.$file.'.');
                }
                $removed[] = $file;
            }
        }

        usort($skipped, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']) ?: strcmp($a['reason'], $b['reason']));
        $skipped = array_values(array_unique($skipped, SORT_REGULAR));

        $report = new IndexReport($partitions, $removed, $skipped, $warnings, $generatedAt);

        if ($check) {
            return $report;
        }

        $this->catalog->write([
            'package_version' => $this->packageVersion,
            'generated_at' => $generatedAt,
            'partitions' => $partitions,
            'removed' => $removed,
            'skipped' => $skipped,
            'warnings' => $warnings,
        ]);

        return $report;
    }

    /**
     * Per-partition caps and duplicate checks, in sorted path order. Once a size cap is reached every
     * later file of the partition is skipped with that reason.
     *
     * @param  list<array{file: SourceFile, chunks: int, abilities: list<string>}>  $entries
     * @param  list<array{path: string, reason: string}>  $skipped
     * @param  list<string>  $warnings
     * @return list<array{file: SourceFile, chunks: int, abilities: list<string>}>
     */
    private function applyCaps(string $name, array $entries, array &$skipped, array &$warnings): array
    {
        $included = [];
        $paths = [];
        $abilities = [];
        $bytes = 0;
        $chunks = 0;
        $capReason = null;

        foreach ($entries as $entry) {
            $file = $entry['file'];

            if ($capReason !== null) {
                $skipped[] = ['path' => $file->displayPath, 'reason' => $capReason];

                continue;
            }

            if (isset($paths[$file->path])) {
                $skipped[] = ['path' => $file->displayPath, 'reason' => 'duplicate_path'];

                continue;
            }

            if ($bytes + $file->bytes > $this->config->maxPartitionBytes) {
                $capReason = 'cap_partition_bytes';
            } elseif ($chunks + $entry['chunks'] > $this->config->maxChunks) {
                $capReason = 'cap_chunks';
            }

            if ($capReason !== null) {
                $skipped[] = ['path' => $file->displayPath, 'reason' => $capReason];
                $warnings[] = 'Partition '.$name.' reached its '.$capReason.' limit; later documents were skipped.';

                continue;
            }

            $merged = array_unique(array_merge($abilities, $entry['abilities']));
            if (count($merged) > self::MAX_ABILITIES) {
                $skipped[] = ['path' => $file->displayPath, 'reason' => 'too_many_abilities'];

                continue;
            }

            $abilities = $merged;
            $paths[$file->path] = true;
            $bytes += $file->bytes;
            $chunks += $entry['chunks'];
            $included[] = $entry;
        }

        return $included;
    }

    /**
     * @param  array<string, mixed>  $counts
     * @return array{tenant: ?string, partition: string, file: string, status: string, documents: int, chunks: int, terms: int, bytes: int, input_fingerprint: string}
     */
    private function entry(?string $tenant, string $name, string $status, array $counts, string $fingerprint): array
    {
        return [
            'tenant' => $tenant,
            'partition' => $name,
            'file' => $name.'.kbi',
            'status' => $status,
            'documents' => (int) ($counts['documents'] ?? 0),
            'chunks' => (int) ($counts['chunks'] ?? 0),
            'terms' => (int) ($counts['terms'] ?? 0),
            'bytes' => (int) ($counts['bytes'] ?? 0),
            'input_fingerprint' => $fingerprint,
        ];
    }
}
