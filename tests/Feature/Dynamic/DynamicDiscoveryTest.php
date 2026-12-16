<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Dynamic;

use Fixtures\GatewayShop\Support\OwnerCheck;
use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Tests\GatewayShopTestCase;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * Record on GatewayShop with the host's own requests, then `ai:discover --traces=<dir>`:
 * the golden report, the CLI line, the cache and the --no-traces / empty-directory baselines.
 */
final class DynamicDiscoveryTest extends GatewayShopTestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('ai-assistant.dynamic.record', true);
        $app['config']->set('ai-assistant.dynamic.trace_path', $this->dir.'/traces');

        // Laravel 12 registers GET/PUT storage/{path} for served disks; the golden holds the shop's own routes only.
        foreach (array_keys((array) $app['config']->get('filesystems.disks', [])) as $disk) {
            $app['config']->set('filesystems.disks.'.$disk.'.serve', false);
        }
    }

    private function traces(): string
    {
        return $this->dir.'/traces';
    }

    private function recordScenario(): void
    {
        $id = $this->aliceOrder->id;

        $this->actingAs($this->alice)->get('/orders/'.$id)->assertOk();
        $this->actingAs($this->bob)->get('/orders/'.$id)->assertForbidden();
        $this->actingAs($this->alice)->get('/orders')->assertOk();
        $this->actingAs($this->alice)->get('/orders/count')->assertOk();
        $this->actingAs($this->alice)->get('/orders/'.$id.'/summary')->assertOk();
        $this->actingAs($this->bob)->get('/orders/'.$id.'/summary')->assertOk(); // the lying owner check admits a stranger
        $this->actingAs($this->alice)->get('/orders/'.$id.'/track')->assertOk(); // writes through a config-resolved service
        $this->actingAs($this->alice)->post('/orders', ['total' => 5])->assertSuccessful();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function discoverWith(array $options = []): int
    {
        config()->set('ai-assistant.discovery.ownership_checks', [OwnerCheck::class.'::owns' => ['model' => 0, 'user' => 1]]);

        return Artisan::call('ai:discover', $options + ['--path' => $this->gatewayShopPath(), '--source' => 'runtime', '--format' => 'all', '--fresh' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        return json_decode((string) file_get_contents($this->dir.'/discovery.json'), true);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function normalized(array $report): array
    {
        unset($report['meta']['generated_at'], $report['meta']['base_path'], $report['meta']['package_version']);
        unset($report['meta']['dynamic']['trace_path'], $report['meta']['dynamic']['trace_files'], $report['meta']['dynamic']['traces_sha256']);

        foreach ($report['operations'] as $i => $op) {
            foreach ($op['evidence'] as $j => $evidence) {
                if (($evidence['source'] ?? null) === 'dynamic') {
                    foreach ($evidence['citations'] as $k => $citation) {
                        $report['operations'][$i]['evidence'][$j]['citations'][$k]['line_start'] = 0; // the test line moves with this file
                    }
                }
            }
            unset($report['operations'][$i]['dynamic']['flag_sources']);
        }

        return $report;
    }

    /**
     * @return array<string, mixed>
     */
    private function opOf(string $slug): array
    {
        foreach ($this->report()['operations'] as $op) {
            if ($op['slug'] === $slug) {
                return $op;
            }
        }

        self::fail('No operation '.$slug);
    }

    public function test_the_recorded_run_matches_the_golden_dynamic_report(): void
    {
        $this->recordScenario();
        self::assertSame(0, $this->discoverWith(['--traces' => $this->traces()]));

        $actual = $this->normalized($this->report());
        $golden = $this->gatewayShopPath().'/golden/discovery-dynamic.json';

        if (getenv('UPDATE_GOLDEN') === '1') {
            file_put_contents($golden, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
        }

        self::assertSame(json_decode((string) file_get_contents($golden), true), $actual);
        self::assertSame('1.2', $actual['meta']['schema_version']);

        // ADR 0015: the 1.2 report is the 1.6 golden plus meta.schema_version and soft_delete on kind=destructive operations.
        $legacy = $actual;
        $legacy['meta']['schema_version'] = '1.1';
        foreach ($legacy['operations'] as $i => $op) {
            self::assertSame($op['kind'] === 'destructive', array_key_exists('soft_delete', $op), $op['slug']);
            unset($legacy['operations'][$i]['soft_delete']);
        }
        self::assertSame(json_decode((string) file_get_contents($this->gatewayShopPath().'/golden/discovery-dynamic-1.6.json'), true), $legacy);
    }

    public function test_the_recorded_run_finds_the_planted_contradictions_and_notes(): void
    {
        $this->recordScenario();
        self::assertSame(0, $this->discoverWith(['--traces' => $this->traces()]));

        $report = $this->report();

        $summary = $this->opOf('order.summary');
        self::assertTrue($summary['has_conflict'], 'C2: the owner-check helper never denies');
        self::assertFalse($summary['eligibility']['read_ok']);
        self::assertSame(['C2'], $summary['dynamic']['contradicted_by']);

        $track = $this->opOf('order.track');
        self::assertTrue($track['has_conflict'], 'C1: a read that writes through a config-resolved service');
        self::assertSame(['C1'], $track['dynamic']['contradicted_by']);

        $get = $this->opOf('order.get');
        self::assertFalse($get['has_conflict']);
        self::assertSame('corroborated', $get['dynamic']['status']);
        self::assertSame(['K1', 'K2', 'K3', 'K4'], $get['dynamic']['corroborated_by']);

        $count = $this->opOf('order.count');
        self::assertFalse($count['has_conflict'], 'N1: last_seen_at is written outside the action');
        self::assertFalse($count['eligibility']['read_ok'], 'a runtime observation never makes a read eligible');
        $notes = array_column(array_filter($count['evidence'], static fn (array $e): bool => ($e['source'] ?? '') === 'dynamic'), 'statement');
        self::assertNotEmpty(array_filter($notes, static fn (string $s): bool => str_contains($s, 'users (update) happened outside the action')));

        $create = $this->opOf('order.create');
        $effects = array_filter($create['evidence'], static fn (array $e): bool => ($e['source'] ?? '') === 'dynamic' && $e['category'] === 'side_effect');
        self::assertCount(1, $effects);
        self::assertStringContainsString('events [OrderPlaced], jobs [NotifyWarehouse], mail [OrderReceipt]', array_values($effects)[0]['statement']);

        self::assertSame(2, $report['stats']['dynamic_contradicted']);
        self::assertSame(1, $report['meta']['dynamic']['accepted_files']);
        self::assertSame(8, $report['meta']['dynamic']['observations']);
        self::assertSame(8, $report['meta']['dynamic']['matched']);
        self::assertTrue($report['meta']['dynamic']['route_source_middleware_checked']);
    }

    public function test_the_cli_and_markdown_show_the_runtime_findings(): void
    {
        $this->recordScenario();
        self::assertSame(0, $this->discoverWith(['--traces' => $this->traces()]));
        $out = Artisan::output();

        self::assertMatchesRegularExpression('/Dynamic corroboration: 1 files, 8 observations — 8 matched, 0 stale, 0 unmatched; \d+ corroborated, 2 contradicted\./', $out);
        self::assertStringContainsString('[runtime] order.summary: Runtime: a non-owner received a successful response', $out);

        $markdown = (string) file_get_contents($this->dir.'/discovery.md');
        self::assertStringContainsString('`[runtime]`', $markdown);
        self::assertStringContainsString('**Runtime `[runtime]`', $markdown);
        self::assertStringContainsString('Runtime traces:** 1 of 1 file(s) accepted', $markdown);
    }

    public function test_no_traces_and_an_empty_directory_give_the_static_baseline(): void
    {
        $this->recordScenario();

        self::assertSame(0, $this->discoverWith(['--no-traces' => true]));
        $noTraces = $this->report();
        self::assertStringNotContainsString('Dynamic corroboration', Artisan::output());

        $empty = $this->dir.'/empty';
        mkdir($empty);
        self::assertSame(0, $this->discoverWith(['--traces' => $empty]));
        $emptyDir = $this->report();

        foreach ([$noTraces, $emptyDir] as $report) {
            unset($report['meta']['generated_at']);
            self::assertArrayNotHasKey('dynamic', $report['meta']);
            self::assertArrayNotHasKey('dynamic_observed', $report['stats']);
            foreach ($report['operations'] as $op) {
                self::assertArrayNotHasKey('dynamic', $op);
                self::assertSame([], array_filter($op['evidence'], static fn (array $e): bool => isset($e['source'])));
            }
        }

        unset($noTraces['meta']['generated_at'], $emptyDir['meta']['generated_at']);
        self::assertSame($noTraces, $emptyDir);
        self::assertSame('1.2', $noTraces['meta']['schema_version']);
    }

    public function test_the_published_manifest_is_unchanged_for_untouched_operations_and_drops_conflicted_ones(): void
    {
        $this->recordScenario();

        self::assertSame(0, $this->discoverWith(['--no-traces' => true]));
        self::assertSame(0, Artisan::call('ai:publish-tools'));
        $baseline = $this->manifestParts();
        self::assertContains('order.summary', array_column($baseline['tools'], 'slug'), 'baseline: the lying helper makes the read look eligible');
        self::assertContains('order.track', array_column($baseline['tools'], 'slug'));

        self::assertSame(0, $this->discoverWith(['--traces' => $this->traces()]));
        self::assertSame(0, Artisan::call('ai:publish-tools'));
        $withTraces = $this->manifestParts();

        self::assertSame(['order.summary', 'order.track'], array_values(array_diff(array_column($baseline['tools'], 'slug'), array_column($withTraces['tools'], 'slug'))));
        $keep = static fn (array $tools): array => array_values(array_filter($tools, static fn (array $t): bool => ! in_array($t['slug'], ['order.summary', 'order.track'], true)));
        self::assertSame(json_encode($keep($baseline['tools'])), json_encode($withTraces['tools']));
        self::assertSame('not read_ok', array_column($withTraces['skipped'], 'reason', 'slug')['order.summary'] ?? null, 'a contradicted read is no longer read_ok');
    }

    /**
     * @return array{tools: list<array<string, mixed>>, skipped: list<array<string, mixed>>}
     */
    private function manifestParts(): array
    {
        $manifest = ToolManifest::load($this->dir.'/tools/manifest.json', ToolManifest::configuredKey());

        return json_decode((string) json_encode(['tools' => $manifest->toArray()['tools'], 'skipped' => $manifest->skipped]), true);
    }

    public function test_the_cache_is_reused_and_invalidated_by_trace_files(): void
    {
        $this->recordScenario();
        $options = ['--traces' => $this->traces(), '--fresh' => false];

        self::assertSame(0, $this->discoverWith($options));
        self::assertStringNotContainsString('Reusing cached analysis', Artisan::output());

        self::assertSame(0, $this->discoverWith($options));
        $out = Artisan::output();
        self::assertStringContainsString('Reusing cached analysis', $out);
        self::assertStringContainsString('Dynamic corroboration:', $out, 'the line also comes from a cached result');

        $file = glob($this->traces().'/trace-*.jsonl')[0];

        // Changed content.
        $original = (string) file_get_contents($file);
        file_put_contents($file, $original.json_encode(['type' => 'unknown-future-record'])."\n");
        self::assertSame(0, $this->discoverWith($options));
        self::assertStringNotContainsString('Reusing cached analysis', Artisan::output(), 'a changed trace file');

        // Added file.
        self::assertSame(0, $this->discoverWith($options));
        self::assertStringContainsString('Reusing cached analysis', Artisan::output());
        copy($file, $this->traces().'/trace-20260101-000000-9-deadbeef.jsonl');
        self::assertSame(0, $this->discoverWith($options));
        self::assertStringNotContainsString('Reusing cached analysis', Artisan::output(), 'an added trace file');

        // Removed file: the fingerprint is content-based, so the earlier state is found again.
        unlink($this->traces().'/trace-20260101-000000-9-deadbeef.jsonl');
        self::assertSame(0, $this->discoverWith($options));
        self::assertStringContainsString('Reusing cached analysis', Artisan::output());

        // A static run never reuses a traced run.
        self::assertSame(0, $this->discoverWith(['--no-traces' => true, '--fresh' => false]));
        self::assertStringNotContainsString('Reusing cached analysis', Artisan::output());

        // Deleting the only trace file is a static run again.
        unlink($file);
        self::assertSame(0, $this->discoverWith($options));
        self::assertStringContainsString('Reusing cached analysis', Artisan::output(), 'the static baseline cached just above');
        self::assertArrayNotHasKey('dynamic', $this->report()['meta']);
    }

    public function test_rejected_trace_files_are_never_hashed_into_the_cache_fingerprint(): void
    {
        $this->recordScenario();
        $options = ['--traces' => $this->traces(), '--fresh' => false];
        $bad = $this->traces().'/trace-20260101-000000-8-badbad01.jsonl';
        file_put_contents($bad, "not json\n");

        self::assertSame(0, $this->discoverWith($options));
        self::assertStringNotContainsString('Reusing cached analysis', Artisan::output());

        // Same rejection, different (rejected) content: nothing the analysis used has changed.
        file_put_contents($bad, "other garbage\n");
        self::assertSame(0, $this->discoverWith($options));
        self::assertStringContainsString('Reusing cached analysis', Artisan::output());
    }

    public function test_the_static_route_source_skips_the_middleware_check(): void
    {
        $this->recordScenario();

        self::assertSame(0, $this->discoverWith(['--traces' => $this->traces(), '--source' => 'static']));

        $report = $this->report();
        self::assertFalse($report['meta']['dynamic']['route_source_middleware_checked']);
        self::assertSame(8, $report['meta']['dynamic']['matched']);
        self::assertStringContainsString('the middleware list was not compared', (string) file_get_contents($this->dir.'/discovery.md'));
    }

    public function test_a_changed_middleware_list_makes_runtime_observations_stale(): void
    {
        $this->recordScenario();
        $file = glob($this->traces().'/trace-*.jsonl')[0];
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        foreach ($lines as $i => $line) {
            $record = json_decode($line, true);
            if (($record['type'] ?? '') === 'request' && $record['route']['uri'] === 'orders' && $record['route']['methods'] === ['GET']) {
                $record['route']['middleware'][] = 'throttle:60,1';
                $lines[$i] = json_encode($record);
            }
        }
        file_put_contents($file, implode("\n", $lines)."\n");

        self::assertSame(0, $this->discoverWith(['--traces' => $this->traces()]));

        $report = $this->report();
        self::assertSame(1, $report['meta']['dynamic']['stale']);
        self::assertSame(7, $report['meta']['dynamic']['matched']);
        self::assertSame(1, $this->opOf('order.list')['dynamic']['stale_observations']);
    }

    public function test_bad_trace_files_and_unreadable_directories_only_warn(): void
    {
        $this->recordScenario();
        file_put_contents($this->traces().'/trace-20260101-000000-8-badbad01.jsonl', "not json at all\n");
        file_put_contents($this->traces().'/trace-20260101-000000-7-badbad02.jsonl', json_encode(['type' => 'header', 'schema_version' => 99])."\n");

        self::assertSame(0, $this->discoverWith(['--traces' => $this->traces()]));
        $out = Artisan::output();
        self::assertStringContainsString('Trace file trace-20260101-000000-8-badbad01.jsonl ignored', $out);
        self::assertStringContainsString('(2 rejected)', $out);
        self::assertSame(2, count($this->report()['meta']['dynamic']['rejected_files']));
        self::assertSame(8, $this->report()['meta']['dynamic']['observations'], 'the good file is still used');

        self::assertSame(0, $this->discoverWith(['--traces' => $this->dir.'/does-not-exist']));
        self::assertStringContainsString('Trace directory is not readable', Artisan::output());
        self::assertArrayNotHasKey('dynamic', $this->report()['meta']);
    }

    public function test_ingest_can_be_switched_off_in_config_but_an_explicit_directory_still_wins(): void
    {
        $this->recordScenario();
        config()->set('ai-assistant.dynamic.ingest', false);

        self::assertSame(0, $this->discoverWith([]));
        self::assertArrayNotHasKey('dynamic', $this->report()['meta']);

        self::assertSame(0, $this->discoverWith(['--traces' => $this->traces()]));
        self::assertArrayHasKey('dynamic', $this->report()['meta']);
    }

    public function test_the_default_trace_directory_is_read_without_options(): void
    {
        $this->recordScenario();

        self::assertSame(0, $this->discoverWith([]));

        self::assertSame(8, $this->report()['meta']['dynamic']['observations']);
    }
}
