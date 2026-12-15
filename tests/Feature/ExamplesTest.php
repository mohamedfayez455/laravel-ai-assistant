<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Fixtures\GatewayShop\Support\OwnerCheck;
use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Dynamic\TraceReader;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Review\FileOverrideRepository;
use MohamedFayez\AiAssistant\Review\ReviewActor;
use MohamedFayez\AiAssistant\Support\FileLock;
use MohamedFayez\AiAssistant\Testing\FakeLlmProvider;
use MohamedFayez\AiAssistant\Tests\ReviewTestCase;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * Keeps the files in examples/ honest. They are produced by the real code paths (ai:discover,
 * the trace recorder, the review API, ai:publish-tools) on the bundled fixtures, with the
 * machine-specific values (time, path, package version) replaced by fixed placeholders.
 *
 * Normal run: the committed inputs (examples/gatewayshop-trace.jsonl, examples/overrides.json)
 * are read and every generated example must be byte-identical to the committed file.
 *
 * Regenerate everything (also re-records the trace and re-authors the overrides):
 *
 *     composer examples        # = REGENERATE_EXAMPLES=1 phpunit --filter ExamplesTest
 */
final class ExamplesTest extends ReviewTestCase
{
    private const VERSION = '1.3.0';

    private const GENERATED_AT = '2026-12-10T10:00:00+00:00';

    private const BASE_PATH = '/path/to/app';

    private const TRACE_PATH = 'storage/ai-assistant/traces';

    private const TRACE_FILE = 'trace-20261210-100000-1-00000001.jsonl';

    /** The host-like test that "made" each request of the recorded scenario, in order. */
    private const SCENARIO_TESTS = [
        'test_owner_can_view_own_order',
        'test_stranger_cannot_view_order',
        'test_owner_can_list_orders',
        'test_order_count',
        'test_owner_can_open_order_summary',
        'test_stranger_can_open_order_summary',
        'test_owner_can_track_order',
        'test_owner_can_create_order',
    ];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('ai-assistant.dynamic.record', true);
        $app['config']->set('ai-assistant.dynamic.trace_path', $this->dir.'/traces');
        $app['config']->set('ai-assistant.tools.auto_enable_reads', false);

        // Laravel 12 registers GET/PUT storage/{path} for served disks; the example holds the shop's own routes only.
        foreach (array_keys((array) $app['config']->get('filesystems.disks', [])) as $disk) {
            $app['config']->set('filesystems.disks.'.$disk.'.serve', false);
        }
    }

    private function regenerate(): bool
    {
        return getenv('REGENERATE_EXAMPLES') === '1';
    }

    private function examples(string $file = ''): string
    {
        return dirname(__DIR__, 2).'/examples/'.$file;
    }

    public function test_the_examples_are_what_the_current_engine_produces(): void
    {
        $generated = [];

        foreach (['CleanShop' => ['cleanshop', ['routes/api.php', 'routes/web.php']], 'LegacyShop' => ['legacyshop', ['routes/web.php']]] as $fixture => [$prefix, $routeFiles]) {
            config()->set('ai-assistant.discovery.route_files', $routeFiles);
            [$json, $md] = $this->discover(dirname(__DIR__).'/Fixtures/'.$fixture, 'static', $this->dir.'/'.$prefix, ['--no-traces' => true]);
            $generated[$prefix.'-discovery.json'] = $json;
            $generated[$prefix.'-discovery.md'] = $md;
        }

        if ($this->regenerate()) {
            $this->recordTrace();
        }

        $traceDir = $this->dir.'/example-traces';
        mkdir($traceDir, 0755, true);
        copy($this->examples('gatewayshop-trace.jsonl'), $traceDir.'/'.self::TRACE_FILE);

        $reader = (new TraceReader(52428800, 67108864, 1000, ['testing'], 20000, 10000))->read($traceDir);
        self::assertSame([], $reader->rejectedFiles(), 'the committed trace must be accepted by the real reader');
        self::assertSame(count(self::SCENARIO_TESTS), count($reader->observations()));

        config()->set('ai-assistant.discovery.ownership_checks', [OwnerCheck::class.'::owns' => ['model' => 0, 'user' => 1]]);
        [$json, $md] = $this->discover($this->gatewayShopPath(), 'runtime', $this->dir, ['--traces' => $traceDir]);
        $generated['gatewayshop-discovery-dynamic.json'] = $json;
        $generated['gatewayshop-discovery-dynamic.md'] = $md;

        if ($this->regenerate()) {
            $this->authorOverrides();
        }

        copy($this->examples('overrides.json'), $this->overridesPath());
        self::assertSame(0, Artisan::call('ai:publish-tools', ['--strict' => true]), 'overrides.json must publish without findings');
        $generated['gatewayshop-tools.json'] = $this->sampleManifest();

        foreach ($generated as $name => $contents) {
            if ($this->regenerate()) {
                file_put_contents($this->examples($name), $contents);
            }

            self::assertSame((string) file_get_contents($this->examples($name)), $contents, 'examples/'.$name.' is stale: run `composer examples`');
        }

        // The committed overrides are valid for the real repository and the published tools carry them.
        $set = (new FileOverrideRepository($this->examples('overrides.json'), new FileLock($this->dir.'/review.lock')))->load();
        self::assertNotNull($set->get('order.get'));
        self::assertSame(['order_count', 'get_my_order', 'order_list'], array_column(json_decode($generated['gatewayshop-tools.json'], true)['tools'], 'name'));

        foreach (array_keys($generated) as $name) {
            self::assertDoesNotMatchRegularExpression('#/home/|/tmp/|/Users/|[A-Z]:\\\\#', (string) file_get_contents($this->examples($name)), $name.' leaks a local path');
        }
        self::assertDoesNotMatchRegularExpression('#/home/|/tmp/|/Users/#', (string) file_get_contents($this->examples('gatewayshop-trace.jsonl')));
        self::assertDoesNotMatchRegularExpression('#/home/|/tmp/|/Users/#', (string) file_get_contents($this->examples('overrides.json')));
    }

    /**
     * examples/knowledge/ (three documents) is indexed for real, searched through `ai:knowledge search --json`
     * as a user of tenant "acme", and used by a scripted chat. Only the model's reply text is scripted.
     */
    public function test_the_knowledge_example_is_what_the_current_engine_produces(): void
    {
        $this->app['config']->set('ai-assistant.knowledge.enabled', true);
        $this->app['config']->set('ai-assistant.knowledge.paths', [$this->examples('knowledge')]);
        $this->app['config']->set('ai-assistant.knowledge.index_path', $this->dir.'/knowledge-index');
        $this->app->bind(TenantResolver::class, static fn (): TenantResolver => new class implements TenantResolver
        {
            public function resolve(AuthContext $ctx): ?string
            {
                return 'acme';
            }
        });

        self::assertSame(0, Artisan::call('ai:knowledge', ['action' => 'index', '--strict' => true]), 'the example documents must index without a skip');

        $query = 'refund within days annual plan';
        self::assertSame(0, Artisan::call('ai:knowledge', ['action' => 'search', 'query' => $query, '--user' => (string) $this->alice->id, '--tenant' => 'acme', '--json' => true]));
        $search = json_decode(Artisan::output(), true);
        self::assertIsArray($search);
        self::assertNotEmpty($search['results']);
        self::assertContains('pricing.md', array_column($search['results'], 'source'));

        $llm = new FakeLlmProvider([
            LlmResponse::toolUse([['id' => 'toolu_example', 'name' => 'search_knowledge', 'input' => ['query' => $query]]]),
            LlmResponse::text('An annual plan can be refunded within 30 days of purchase; after that the unused months are credited to your next invoice [K1].'),
        ]);
        $this->app->instance(LlmProvider::class, $llm);

        $chat = AiAssistant::chat([['role' => 'user', 'content' => 'Can I get a refund on my annual plan?']], $this->alice);
        self::assertNotEmpty($chat->sources);

        $seen = end($llm->requests[1]->messages)->content[0];
        $response = $chat->toArray();
        $response['chat_id'] = '00000000-0000-4000-8000-000000000000';

        $contents = json_encode([
            'note' => 'Real output of the knowledge base on examples/knowledge, as a user of tenant "acme". Only the model\'s reply text is scripted (a fake model); the search, the excerpts the model receives and the sources come from the package.',
            'search' => [
                'command' => 'php artisan ai:knowledge search "'.$query.'" --user=1 --tenant=acme --json',
                'output' => $search,
            ],
            'chat' => [
                'question' => 'Can I get a refund on my annual plan?',
                'tool_result_seen_by_the_model' => json_decode((string) $seen['content'], true),
                'response' => $response,
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        if ($this->regenerate()) {
            file_put_contents($this->examples('knowledge-search.json'), $contents);
        }

        self::assertSame((string) file_get_contents($this->examples('knowledge-search.json')), $contents, 'examples/knowledge-search.json is stale: run `composer examples`');
        self::assertSame($this->alice->id, 1, 'the example command line says --user=1');

        $files = [$this->examples('knowledge-search.json')];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->examples('knowledge'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = $file->getPathname();
        }

        self::assertCount(4, $files);
        foreach ($files as $file) {
            self::assertDoesNotMatchRegularExpression('#/home/|/tmp/|/Users/|[A-Z]:\\\\#', (string) file_get_contents($file), $file.' leaks a local path');
        }
    }

    /**
     * Runs `ai:discover` and returns the report with the machine-specific values replaced.
     *
     * @param  array<string, mixed>  $options
     * @return array{0: string, 1: string} JSON, Markdown
     */
    private function discover(string $path, string $source, string $outDir, array $options): array
    {
        @mkdir($outDir, 0755, true);
        self::assertSame(0, Artisan::call('ai:discover', $options + ['--path' => $path, '--source' => $source, '--format' => 'all', '--output' => $outDir, '--fresh' => true]));

        $report = json_decode((string) file_get_contents($outDir.'/discovery.json'), true);
        $meta = $report['meta'];

        $report['meta']['generated_at'] = self::GENERATED_AT;
        $report['meta']['base_path'] = self::BASE_PATH;
        $report['meta']['package_version'] = self::VERSION;
        if (isset($report['meta']['dynamic'])) {
            $report['meta']['dynamic']['trace_path'] = self::TRACE_PATH;
        }

        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        $md = strtr((string) file_get_contents($outDir.'/discovery.md'), [
            (string) $meta['generated_at'] => self::GENERATED_AT,
            (string) $meta['base_path'] => self::BASE_PATH,
            '**Package:** '.$meta['package_version'] => '**Package:** '.self::VERSION,
        ]);

        // Later steps (review, publish) read the normalized report, exactly like the committed example.
        file_put_contents($outDir.'/discovery.json', $json);
        file_put_contents($outDir.'/discovery.md', $md);

        return [$json, $md];
    }

    /**
     * Records the GatewayShop scenario with the real recorder and stores it as the example trace,
     * attributed to host-like tests (the package's own test file is not what a host would show).
     */
    private function recordTrace(): void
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

        $files = glob($this->dir.'/traces/trace-*.jsonl') ?: [];
        self::assertCount(1, $files);
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($files[0]))));
        self::assertCount(count(self::SCENARIO_TESTS) + 1, $lines);

        $out = [];
        foreach ($lines as $i => $line) {
            $record = json_decode($line, true);

            if ($i === 0) {
                $record['package_version'] = self::VERSION;
                $record['created_at'] = self::GENERATED_AT;
                $record['php'] = '8.3.0';
                $record['laravel'] = '11.0.0';
            } else {
                $record['test'] = [
                    'class' => 'Tests\\Feature\\OrderTest',
                    'method' => self::SCENARIO_TESTS[$i - 1],
                    'file' => 'tests/Feature/OrderTest.php',
                    'line' => 20 + $i * 10,
                ];
            }

            $out[] = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        file_put_contents($this->examples('gatewayshop-trace.jsonl'), implode("\n", $out)."\n");
    }

    /**
     * Writes examples/overrides.json through the review API (so the fingerprints and digests are real),
     * with a fixed review date.
     */
    private function authorOverrides(): void
    {
        @unlink($this->overridesPath());
        $by = new ReviewActor('jane', ReviewActor::SOURCE_CLI, false);
        $m = $this->manager();

        $m->enable('order.get', $by, 'Reviewed: the policy scopes it to the owner.');
        $m->edit('order.get', [
            'name' => 'get_my_order',
            'description' => "Show one of the caller's orders by its id.",
            'parameters' => ['order' => 'Numeric order id, for example 1042.'],
        ], $by, 'Reviewed: the policy scopes it to the owner.');
        $m->enable('order.list', $by);
        $m->forceEnable('order.count', 'It only counts the caller\'s rows: the Order model has a global scope registered by the app\'s own service provider, which the analyzer does not follow.', $by);

        $data = json_decode((string) file_get_contents($this->overridesPath()), true);
        foreach ($data['overrides'] as $slug => $override) {
            $data['overrides'][$slug]['reviewed_at'] = '2026-12-10T10:00:00Z';
        }
        file_put_contents($this->examples('overrides.json'), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    /**
     * The manifest just published, with the machine-specific values replaced. The hash covers the
     * tools only and is keyed with the test application's key, so it is a sample, not a value to reuse.
     */
    private function sampleManifest(): string
    {
        $manifest = $this->manifestArray();
        $manifest['generated_at'] = '2026-12-10T10:00:00Z';
        $manifest['package_version'] = self::VERSION;
        $manifest['report']['path'] = 'ai-assistant/reports/discovery.json';
        $manifest['version'] = 1; // the test app had published once before (setUp)
        $manifest['parent_version'] = null;

        // Still a manifest the real loader accepts (the hash is over the tools only).
        file_put_contents($this->manifestPath(), json_encode($manifest));
        ToolManifest::load($this->manifestPath(), ToolManifest::configuredKey());

        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }
}
