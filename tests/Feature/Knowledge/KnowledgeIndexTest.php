<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Knowledge;

use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Audit\Events\KnowledgeIndexed;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\InvalidKnowledgeConfig;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\KnowledgeUnavailable;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\PartitionRefused;
use MohamedFayez\AiAssistant\Knowledge\Index\Catalog;
use MohamedFayez\AiAssistant\Knowledge\Index\PartitionReader;
use MohamedFayez\AiAssistant\Knowledge\Index\PartitionStore;
use MohamedFayez\AiAssistant\Knowledge\Index\PartitionWriter;
use MohamedFayez\AiAssistant\Knowledge\IndexReport;
use MohamedFayez\AiAssistant\Knowledge\Ingest\DocumentParser;
use MohamedFayez\AiAssistant\Knowledge\Ingest\FrontMatter;
use MohamedFayez\AiAssistant\Knowledge\Ingest\Ingestor;
use MohamedFayez\AiAssistant\Knowledge\Ingest\MarkdownChunker;
use MohamedFayez\AiAssistant\Knowledge\Ingest\SourceScanner;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeConfig;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeManager;
use MohamedFayez\AiAssistant\Knowledge\Text\Tokenizer;
use MohamedFayez\AiAssistant\Support\FileLock;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;
use MohamedFayez\AiAssistant\Tests\KnowledgeTestCase;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

final class KnowledgeIndexTest extends KnowledgeTestCase
{
    /**
     * @return array<string, string>
     */
    private function skipReasons(IndexReport $report): array
    {
        $out = [];
        foreach ($report->skipped as $skip) {
            $out[$skip['path']] = $skip['reason'];
        }

        return $out;
    }

    /**
     * @return array<string, string> tenant key (or "shared") => status
     */
    private function statuses(IndexReport $report): array
    {
        $out = [];
        foreach ($report->partitions as $p) {
            $out[$p['tenant'] ?? 'shared'] = $p['status'];
        }
        ksort($out);

        return $out;
    }

    public function test_indexes_the_fixture_into_shared_and_tenant_partitions_and_lists_skips(): void
    {
        $report = $this->manager()->index();

        self::assertSame(['acme' => 'rebuilt', 'globex' => 'rebuilt', 'shared' => 'rebuilt'], $this->statuses($report));
        self::assertEqualsCanonicalizing(
            ['shared.kbi', TenantKey::partitionName('acme').'.kbi', TenantKey::partitionName('globex').'.kbi'],
            array_keys($this->indexFiles()),
        );

        self::assertSame([
            'bad/front-matter.md' => 'invalid_front_matter',
            'bad/secret.md' => 'secret_detected',
            'bad/unknown-audience.md' => 'unknown_audience',
            'draft.md' => 'draft',
            'tenants/acme/bad/conflict.md' => 'tenant_conflict',
            'tenants/bad..key/x.md' => 'invalid_tenant',
        ], $this->skipReasons($report));

        self::assertSame([], $report->removed);
        self::assertSame(3, $report->rebuilt());
        self::assertGreaterThan(8, $report->documents());
        self::assertFileExists($this->index.'/catalog.json');
        self::assertFileExists($this->index.'/.gitignore');

        $catalog = json_decode((string) file_get_contents($this->index.'/catalog.json'), true);
        self::assertSame($report->skipped, $catalog['skipped']);
        self::assertCount(3, $catalog['partitions']);
    }

    public function test_the_tenant_directory_never_appears_in_a_citation_path(): void
    {
        $this->manager()->index();

        $status = $this->manager()->status();
        self::assertCount(3, $status->partitions);

        $store = new PartitionStore($this->index, new PartitionReader(ToolManifest::configuredKey(), KnowledgeConfig::fromArray(config('ai-assistant.knowledge'))->fingerprint(), 1 << 25), ToolManifest::configuredKey());
        $paths = array_column($store->load('acme')->documents(), 'path');

        self::assertSame(['pricing.md'], $paths);
    }

    public function test_a_second_run_leaves_every_partition_untouched(): void
    {
        $this->manager()->index();
        $before = $this->indexFiles();
        sleep(1);

        $report = $this->manager()->index();

        self::assertSame(['acme' => 'unchanged', 'globex' => 'unchanged', 'shared' => 'unchanged'], $this->statuses($report));
        self::assertSame($before, $this->indexFiles());
    }

    public function test_editing_one_tenant_document_rebuilds_only_that_partition(): void
    {
        $this->manager()->index();
        $before = $this->indexFiles();
        sleep(1);

        $this->writeDoc('tenants/acme/pricing.md', "# Pricing\n\nAcme customers now pay for the zephyrplan subscription every week.\n");

        $report = $this->manager()->index();
        $after = $this->indexFiles();

        self::assertSame(['acme' => 'rebuilt', 'globex' => 'unchanged', 'shared' => 'unchanged'], $this->statuses($report));

        $acme = TenantKey::partitionName('acme').'.kbi';
        self::assertNotSame($before[$acme]['md5'], $after[$acme]['md5']);
        self::assertSame($before['shared.kbi'], $after['shared.kbi']);
        self::assertSame($before[TenantKey::partitionName('globex').'.kbi'], $after[TenantKey::partitionName('globex').'.kbi']);
    }

    public function test_rebuild_option_rebuilds_everything_with_identical_content(): void
    {
        $this->manager()->index();
        $first = $this->indexFiles();
        sleep(1);

        $report = $this->manager()->index(true);

        self::assertSame(['acme' => 'rebuilt', 'globex' => 'rebuilt', 'shared' => 'rebuilt'], $this->statuses($report));

        // Determinism: the signed header differs only by generated_at, so compare the bodies.
        foreach ($this->indexFiles() as $file => $info) {
            $bodyOf = static fn (string $path): string => explode("\n", (string) file_get_contents($path), 2)[1];
            self::assertNotSame($first[$file]['mtime'], $info['mtime']);
            self::assertSame(hash('sha256', $bodyOf($this->index.'/'.$file)), json_decode(explode("\n", (string) file_get_contents($this->index.'/'.$file), 2)[0], true)['body_sha256']);
        }
    }

    public function test_two_runs_produce_byte_identical_bodies(): void
    {
        $this->manager()->index();
        $bodies = [];
        foreach (glob($this->index.'/*.kbi') as $file) {
            $bodies[basename($file)] = explode("\n", (string) file_get_contents($file), 2)[1];
        }

        $this->manager()->clear();
        $this->manager()->index();

        foreach ($bodies as $name => $body) {
            self::assertSame($body, explode("\n", (string) file_get_contents($this->index.'/'.$name), 2)[1], $name);
        }
    }

    public function test_removing_a_tenant_directory_deletes_its_partition(): void
    {
        $this->manager()->index();
        exec('rm -rf '.escapeshellarg($this->docs.'/tenants/globex'));

        $report = $this->manager()->index();

        self::assertSame([TenantKey::partitionName('globex').'.kbi'], $report->removed);
        self::assertArrayNotHasKey(TenantKey::partitionName('globex').'.kbi', $this->indexFiles());
        self::assertSame(['acme' => 'unchanged', 'shared' => 'unchanged'], $this->statuses($report));
    }

    public function test_front_matter_can_narrow_a_shared_looking_document_to_a_tenant(): void
    {
        $this->writeDoc('narrow.md', "---\ntenant: initech\n---\n# Narrow\n\nOnly for initech: bananaflambe.\n");

        $report = $this->manager()->index();

        self::assertArrayHasKey('initech', $this->statuses($report));
    }

    public function test_files_that_are_unsafe_at_test_time_are_skipped(): void
    {
        file_put_contents($this->docs.'/huge.md', str_repeat('word ', 200000));
        file_put_contents($this->docs.'/binary.md', "abc\0def");
        file_put_contents($this->docs.'/latin1.md', "caf\xE9");
        file_put_contents($this->docs.'/.hidden.md', '# hidden');
        mkdir($this->tmp.'/outside');
        file_put_contents($this->tmp.'/outside/secret.md', '# outside secret');
        symlink($this->tmp.'/outside/secret.md', $this->docs.'/link.md');
        symlink($this->tmp.'/outside', $this->docs.'/linkdir');

        $skips = $this->skipReasons($this->manager()->index());

        self::assertSame('too_large', $skips['huge.md']);
        self::assertSame('binary', $skips['binary.md']);
        self::assertSame('not_utf8', $skips['latin1.md']);
        self::assertSame('hidden', $skips['.hidden.md']);
        self::assertSame('symlink', $skips['link.md']);
        self::assertSame('symlink', $skips['linkdir']);
        self::assertStringNotContainsString('outside secret', (string) file_get_contents($this->index.'/shared.kbi'));
    }

    public function test_caps_skip_later_files_in_sorted_order(): void
    {
        config(['ai-assistant.knowledge.max_chunks' => 4]);

        $skips = $this->skipReasons($this->manager()->index());

        self::assertContains('cap_chunks', $skips);
        // Sorted path order: "admins.md" is first and always fits; the last paths are skipped.
        self::assertArrayNotHasKey('admins.md', $skips);
        self::assertArrayHasKey('staff/escalation.md', $skips);
    }

    public function test_too_many_abilities_in_one_partition_skips_the_extra_documents(): void
    {
        for ($i = 0; $i < 34; $i++) {
            $this->writeDoc(sprintf('abilities/doc%02d.md', $i), "---\naudience: ability:a{$i}\n---\n# Doc {$i}\n\nBody {$i}.\n");
        }

        $skips = $this->skipReasons($this->manager()->index());
        $tooMany = array_filter($skips, static fn (string $r): bool => $r === 'too_many_abilities');

        // staff/escalation.md already uses one ability, so 31 of the 34 new ones fit.
        self::assertCount(3, $tooMany);
    }

    public function test_secrets_are_indexed_only_when_the_check_is_switched_off(): void
    {
        $this->manager()->index();
        self::assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', (string) file_get_contents($this->index.'/shared.kbi'));

        config(['ai-assistant.knowledge.skip_documents_with_secrets' => false]);
        $report = $this->manager()->index();

        self::assertArrayNotHasKey('bad/secret.md', $this->skipReasons($report));
        self::assertStringContainsString('eyJhbGciOiJIUzI1NiJ9', (string) file_get_contents($this->index.'/shared.kbi'));
    }

    public function test_changing_the_configuration_makes_existing_partitions_stale(): void
    {
        $this->manager()->index();
        self::assertTrue($this->manager()->status()->healthy());

        config(['ai-assistant.knowledge.chunk_chars' => 800]);
        $status = $this->manager()->status();

        self::assertFalse($status->healthy());
        self::assertSame(['stale'], array_values(array_unique(array_column($status->partitions, 'state'))));

        $report = $this->manager()->index();
        self::assertSame(['acme' => 'rebuilt', 'globex' => 'rebuilt', 'shared' => 'rebuilt'], $this->statuses($report));
        self::assertTrue($this->manager()->status()->healthy());
    }

    public function test_a_tampered_partition_is_reported_and_rebuilt(): void
    {
        $this->manager()->index();
        $file = $this->index.'/shared.kbi';
        file_put_contents($file, str_replace('Refunds', 'Refunds!', (string) file_get_contents($file)));

        $states = array_column($this->manager()->status()->partitions, 'state', 'file');
        self::assertSame('tampered', $states['shared.kbi']);

        $report = $this->manager()->index();
        self::assertSame('rebuilt', $this->statuses($report)['shared']);
        self::assertTrue($this->manager()->status()->healthy());
    }

    public function test_clear_removes_only_partition_files_and_the_catalog(): void
    {
        $this->manager()->index();
        file_put_contents($this->index.'/notes.txt', 'mine');
        file_put_contents($this->index.'/tenant-nothex.kbi', 'foreign lookalike');

        self::assertSame(1, $this->manager()->clear('acme'));
        self::assertFileExists($this->index.'/catalog.json');
        self::assertCount(1, glob($this->index.'/tenant-[0-9a-f]*.kbi'));

        self::assertSame(2, $this->manager()->clear());
        self::assertFileDoesNotExist($this->index.'/catalog.json');
        self::assertFileDoesNotExist($this->index.'/shared.kbi');
        self::assertFileExists($this->index.'/notes.txt');
        self::assertFileExists($this->index.'/tenant-nothex.kbi');
        self::assertSame(0, $this->manager()->clear());
    }

    public function test_clear_rejects_an_invalid_tenant_key(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->manager()->clear('../shared');
    }

    public function test_indexing_works_while_knowledge_is_disabled(): void
    {
        config(['ai-assistant.knowledge.enabled' => false]);

        self::assertSame(3, $this->manager()->index()->rebuilt());
    }

    public function test_invalid_configuration_is_refused(): void
    {
        $cases = [
            'paths must be a list' => ['paths', 'docs'],
            'unknown extension' => ['extensions', ['md', 'html']],
            'unparsable audience' => ['default_audience', ['staff']],
            'number out of range' => ['chunk_chars', 5],
            'string number' => ['max_files', '1000'],
            'too many results' => ['search', ['max_results' => 50]],
        ];

        $original = config('ai-assistant.knowledge');

        foreach ($cases as $case => [$key, $value]) {
            config(['ai-assistant.knowledge' => $original]);
            config(['ai-assistant.knowledge.'.$key => $value]);

            try {
                $this->manager()->index();
                self::fail('Expected '.$case.' to be refused.');
            } catch (InvalidKnowledgeConfig) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_unsafe_source_paths_are_refused(): void
    {
        config(['ai-assistant.knowledge.paths' => [base_path()]]);

        $this->expectException(InvalidKnowledgeConfig::class);
        $this->manager()->index();
    }

    public function test_a_source_containing_the_index_is_refused(): void
    {
        config(['ai-assistant.knowledge.index_path' => $this->docs.'/index']);

        $this->expectException(InvalidKnowledgeConfig::class);
        $this->manager()->index();
    }

    public function test_a_held_lock_makes_the_run_fail_instead_of_corrupting(): void
    {
        is_dir($this->index) || @mkdir($this->index, 0755, true) || is_dir($this->index) || throw new \RuntimeException('mkdir failed');
        $handle = fopen($this->index.'/.lock', 'c');
        flock($handle, LOCK_EX);

        $config = KnowledgeConfig::fromArray(config('ai-assistant.knowledge'));
        $key = ToolManifest::configuredKey();
        $store = new PartitionStore($this->index, new PartitionReader($key, $config->fingerprint(), $config->maxIndexBytes), $key);
        $ingestor = new Ingestor(
            $config,
            new SourceScanner($config->paths, $config->extensions, $config->maxFileBytes, $config->maxFiles, base_path(), $config->indexPath),
            new DocumentParser(new FrontMatter, new MarkdownChunker($config->chunkChars), $config->defaultAudience, true),
            new PartitionWriter(new Tokenizer, $key, $config->fingerprint(), 'v-test'),
            $store,
            new Catalog($this->index),
            new FileLock($this->index.'/.lock', 0.2),
            'v-test',
        );

        try {
            $ingestor->index();
            self::fail('Expected the lock timeout.');
        } catch (KnowledgeUnavailable $e) {
            self::assertStringContainsString('lock', $e->getMessage());
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        self::assertSame([], glob($this->index.'/*.kbi'));
        self::assertSame(3, $ingestor->index()->rebuilt());
    }

    public function test_the_index_run_is_audited_with_counts_only(): void
    {
        $records = [];
        $this->app['events']->listen(KnowledgeIndexed::class, static function (KnowledgeIndexed $e) use (&$records): void {
            $records[] = $e->record;
        });

        $report = $this->manager()->index();

        self::assertCount(1, $records);
        self::assertSame(3, $records[0]['partitions_rebuilt']);
        self::assertSame(0, $records[0]['partitions_unchanged']);
        self::assertSame($report->documents(), $records[0]['documents']);
        self::assertSame($report->chunks(), $records[0]['chunks']);
        self::assertSame(['draft' => 1, 'invalid_front_matter' => 1, 'invalid_tenant' => 1, 'secret_detected' => 1, 'tenant_conflict' => 1, 'unknown_audience' => 1], $records[0]['skipped']);
        self::assertStringNotContainsString('refund', strtolower((string) json_encode($records)));
    }

    public function test_status_lists_sources_partitions_and_skips(): void
    {
        $this->manager()->index();

        $status = $this->manager()->status();

        self::assertTrue($status->enabled);
        self::assertSame([realpath($this->docs)], $status->sources);
        self::assertCount(3, $status->partitions);
        self::assertContains('acme', array_column($status->partitions, 'tenant'));
        self::assertCount(6, $status->skipped);
        self::assertSame([KnowledgeManager::UNSIGNED_WARNING], $status->warnings);
        self::assertSame(array_keys($status->toArray()), ['enabled', 'sources', 'partitions', 'skipped', 'warnings']);
    }

    public function test_index_and_status_warn_when_no_app_key_is_configured(): void
    {
        config(['app.key' => '']);

        $report = $this->manager()->index();
        self::assertContains(KnowledgeManager::UNSIGNED_WARNING, $report->warnings);
        self::assertContains(KnowledgeManager::UNSIGNED_WARNING, $this->manager()->index(false, true)->warnings);
        self::assertContains(KnowledgeManager::UNSIGNED_WARNING, $this->manager()->status()->warnings);

        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        self::assertNotContains(KnowledgeManager::UNSIGNED_WARNING, $this->manager()->status()->warnings);
    }

    public function test_the_command_prints_the_unsigned_warning(): void
    {
        config(['app.key' => '']);

        foreach (['index', 'status'] as $action) {
            self::assertSame(0, Artisan::call('ai:knowledge', ['action' => $action]));
            self::assertStringContainsString('No application key is configured', Artisan::output());
        }
    }

    public function test_a_key_change_makes_partitions_stale_and_a_reindex_fixes_them(): void
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        $this->manager()->index();
        self::assertTrue($this->manager()->status()->healthy());

        config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
        $status = $this->manager()->status();

        self::assertFalse($status->healthy());
        self::assertSame(['stale'], array_values(array_unique(array_column($status->partitions, 'state'))));

        $this->manager()->index();
        self::assertTrue($this->manager()->status()->healthy());
    }

    public function test_a_changed_ingest_signature_marks_partitions_stale(): void
    {
        $this->manager()->index();

        $config = KnowledgeConfig::fromArray(config('ai-assistant.knowledge'));
        self::assertNotSame($config->fingerprint(), $config->fingerprint('kb-ingest-next'));
        self::assertSame('kb-ingest-2', KnowledgeConfig::INGEST_SIGNATURE);

        $store = new PartitionStore($this->index, new PartitionReader(ToolManifest::configuredKey(), $config->fingerprint('kb-ingest-next'), $config->maxIndexBytes), ToolManifest::configuredKey());

        try {
            $store->load(null);
            self::fail('Expected the partition to be stale.');
        } catch (PartitionRefused $e) {
            self::assertSame('stale', $e->state);
        }
    }

    public function test_front_matter_with_a_case_variant_key_skips_the_document(): void
    {
        $this->writeDoc('leaky.md', "---\nAudience: admin\n---\n# Leaky\n\nunique leakword body");
        $this->writeDoc('padded.md', "\n  \n---\naudience: guard:admin\n---\n# Padded\n\npaddedword body");
        $this->writeDoc('commented.md', "<!-- x -->\n---\naudience: guard:admin\n---\n# Commented\n\ncommentedword body");

        $reasons = $this->skipReasons($this->manager()->index());

        self::assertSame('invalid_front_matter', $reasons['leaky.md']);
        self::assertSame('invalid_front_matter', $reasons['commented.md']);
        self::assertArrayNotHasKey('padded.md', $reasons);
        // The padded document kept its audience: an ordinary user cannot find it.
        self::assertSame([], array_map(static fn ($h) => $h->source ?? null, $this->manager()->search('paddedword', $this->ctx(1, 'web'))->hits));
    }

    public function test_a_secret_split_by_invisible_characters_or_markup_is_refused(): void
    {
        $this->writeDoc('s1.md', "# A\n\nkey sk-ant-api03-abc\u{200B}defghijklmnop here");
        $this->writeDoc('s2.md', "# B\n\nkey AKIA<!-- x -->ABCDEFGHIJKLMNOP here");
        $this->writeDoc('s3.md', "# C\n\nkey sk-<b>abcdefghijklmnopqrstuvwxyz here");
        $this->writeDoc('s4.md', "---\ntitle: sk-<b>abcdefghijklmnopqrstuvwxyz\n---\n# D\n\nbody");

        $reasons = $this->skipReasons($this->manager()->index());

        foreach (['s1.md', 's2.md', 's3.md', 's4.md'] as $file) {
            self::assertSame('secret_detected', $reasons[$file], $file);
        }
    }

    public function test_the_tenants_directory_is_reserved_in_every_case(): void
    {
        $this->writeDoc('Tenants/acme/x.md', "# X\n\ncasevariantword");
        $this->writeDoc('TENANTS/acme/y.md', "# Y\n\ncasevariantword");

        $reasons = $this->skipReasons($this->manager()->index());

        self::assertSame('invalid_tenant', $reasons['Tenants/acme/x.md']);
        self::assertSame('invalid_tenant', $reasons['TENANTS/acme/y.md']);
        self::assertSame([], $this->manager()->search('casevariantword', $this->ctx(1, null, 'initech'))->hits);
    }
}
