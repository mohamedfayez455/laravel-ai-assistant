<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Carbon\Carbon;
use Fixtures\GatewayShop\Models\Address;
use Fixtures\GatewayShop\Models\Note;
use Fixtures\GatewayShop\Models\User;
use Fixtures\GatewayShop\Support\OwnerCheck;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Audit\Events\UsageRecorded;
use MohamedFayez\AiAssistant\Chat\SystemPrompt;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\DestructiveTargetLabeler;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Dynamic\TraceReader;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Review\FileOverrideRepository;
use MohamedFayez\AiAssistant\Review\ReviewActor;
use MohamedFayez\AiAssistant\Support\FileLock;
use MohamedFayez\AiAssistant\Testing\FakeLlmProvider;
use MohamedFayez\AiAssistant\Tests\ReviewTestCase;
use MohamedFayez\AiAssistant\Tests\Support\RankingCatalog;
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

        // The destructive example reads its audit lines back from this channel (audit stays off unless a test turns it on).
        $app['config']->set('ai-assistant.audit.channel', 'examples_audit');
        $app['config']->set('logging.channels.examples_audit', ['driver' => 'single', 'path' => $this->dir.'/audit.log', 'level' => 'debug']);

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
        is_dir($traceDir) || @mkdir($traceDir, 0755, true) || is_dir($traceDir) || throw new \RuntimeException('mkdir failed');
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
     * examples/writes/: a write sign-off authored through the review API, the write tool entry of a real publish,
     * a chat that only proposes (the HTTP response carries `pending_confirmations`) and the confirm endpoint's answers
     * (completed, a replay, and a host 422 that was not performed). Only the model's reply text is scripted.
     */
    public function test_the_writes_example_is_what_the_current_engine_produces(): void
    {
        Carbon::setTestNow('2026-12-10T10:00:00Z');
        $this->beforeApplicationDestroyed(static fn () => Carbon::setTestNow());

        $config = $this->app['config'];
        $config->set('app.url', 'http://localhost');
        $config->set('cache.default', 'array');
        $config->set('ai-assistant.tools.allow_writes', true);
        $config->set('ai-assistant.http.enabled', true);
        $config->set('ai-assistant.http.middleware', ['web', 'auth']);

        // The shop's write routes and the package's own routes (registered at boot only with these switches on).
        Route::group([], $this->gatewayShopPath().'/routes/writes.php');
        Route::group([], dirname(__DIR__, 2).'/routes/ai-assistant.php');
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->app['router']->getRoutes()->refreshActionLookups();

        // Fixed timestamps in the host's answer.
        DB::table('orders')->update(['created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00']);

        self::assertSame(0, Artisan::call('ai:discover', ['--path' => $this->gatewayShopPath(), '--source' => 'runtime', '--format' => 'json', '--output' => $this->dir, '--no-traces' => true, '--fresh' => true]));

        if ($this->regenerate()) {
            @unlink($this->overridesPath());
            $by = new ReviewActor('jane', ReviewActor::SOURCE_CLI, false);
            $this->manager()->enable('shop_write.update', $by, null, 'Owner-only update: ShopOrderPolicy@update is checked in the controller. No test covers it yet (ticket OPS-91).');
            $this->manager()->enable('shop_write.add_note', $by, null, 'Owner-only: ShopOrderPolicy@update is checked in the controller; the FormRequest rejects bad notes.');

            $data = json_decode((string) file_get_contents($this->overridesPath()), true);
            foreach ($data['overrides'] as $slug => $override) {
                $data['overrides'][$slug]['reviewed_at'] = '2026-12-10T10:00:00Z';
            }
            @mkdir($this->examples('writes'), 0755, true);
            file_put_contents($this->examples('writes/overrides.json'), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        }

        copy($this->examples('writes/overrides.json'), $this->overridesPath());
        self::assertSame(0, Artisan::call('ai:publish-tools', ['--strict' => true]), 'writes/overrides.json must publish without findings');

        $manifest = $this->manifestArray();
        $tools = array_column($manifest['tools'], null, 'slug');
        self::assertEqualsCanonicalizing(['shop_write.update', 'shop_write.add_note'], array_keys($tools));
        self::assertTrue(ToolManifest::load($this->manifestPath(), ToolManifest::configuredKey())->tool('shop_write_update')->isWrite());

        $order = $this->aliceOrder->id;
        $id1 = '3f9a1c7e5b2d4f80a6c1e9d3b7f50a42';
        $id2 = 'b81d6e0a94c2437f9e5a1d2c8f60b73e';
        $chatId = '00000000-0000-4000-8000-000000000000';
        $swap = [$chatId => null];

        $llm = new FakeLlmProvider([
            LlmResponse::toolUse([['id' => 'toolu_example', 'name' => 'shop_write_update', 'input' => ['order' => $order, 'note' => 'Leave it at the door']]]),
            LlmResponse::text('I have asked you to confirm this change to order '.$order.'. It is not done until you confirm.'),
        ]);
        $this->app->instance(LlmProvider::class, $llm);

        $http = $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'Add the note "Leave it at the door" to order '.$order.'.']]]);
        $http->assertOk();
        $chat = $http->json();
        $first = $chat['pending_confirmations'][0]['id'];
        $swap[$chat['chat_id']] = $chatId;
        $swap[$first] = $id1;
        self::assertSame('open', DB::table('orders')->where('id', $order)->value('status'));
        self::assertNull(DB::table('orders')->where('id', $order)->value('note'), 'the chat run changed nothing');

        $seen = json_decode((string) end($llm->requests[1]->messages)->content[0]['content'], true);

        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $completed = $this->actingAs($this->alice)->withHeaders($headers)->postJson('/ai-assistant/confirmations/'.$first);
        $completed->assertOk();
        $replay = $this->actingAs($this->alice)->withHeaders($headers)->postJson('/ai-assistant/confirmations/'.$first);
        $replay->assertOk();
        self::assertTrue($replay->json('replayed'));
        self::assertSame('Leave it at the door', DB::table('orders')->where('id', $order)->value('note'));

        // A second proposal (from PHP, as a host would) that the host's FormRequest rejects with a 422.
        $ctx = GuardAuthContext::for($this->alice, 'web');
        $bad = AiAssistant::confirmations()->propose('shop_write_add_note', ['order' => $order, 'note' => 'invalid'], $ctx, $chatId);
        $swap[$bad->id] = $id2;
        $rejected = $this->actingAs($this->alice)->withHeaders($headers)->postJson('/ai-assistant/confirmations/'.$bad->id);
        $rejected->assertOk();
        self::assertSame('no', $rejected->json('performed'));
        self::assertSame('validation_error', $rejected->json('result.status'));

        // Objects, not arrays: an empty `payload` stays {} exactly as the endpoint sends it.
        $encode = static fn (array $data): string => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $fix = static fn (string $json): string => strtr($json, array_filter($swap, static fn ($v) => $v !== null));

        $tool = $tools['shop_write.update'];
        $generated = [
            'writes/write-tool.json' => $fix($encode([
                'note' => 'The write tool entry of a real ai:publish-tools run (tools.allow_writes on) for shop_write.update, signed off in overrides.json. manifest_hash is an HMAC keyed with a throwaway test key: a SAMPLE that will not verify in your app. A real manifest is signed with your APP_KEY and built per environment, not committed.',
                'manifest_hash' => $manifest['manifest_hash'],
                'tool' => $tool,
            ]))."\n",
            'writes/chat-pending.json' => $fix($encode([
                'note' => 'Real output of the package. A chat turn in which the model proposed a write: nothing ran. Only the model\'s reply text is scripted (a fake model); the ids are fixed placeholders (real ones are random).',
                'question' => 'Add the note "Leave it at the door" to order '.$order.'.',
                'tool_result_seen_by_the_model' => $seen,
                'response' => $chat,
            ]))."\n",
            'writes/confirm-responses.json' => $fix($encode([
                'note' => 'Real answers of POST /ai-assistant/confirmations/{id} (the request carries X-Requested-With: XMLHttpRequest and no body). Whatever the host route answers is HTTP 200 here, with `result` and `performed`; a repeat returns the stored outcome with replayed: true and does not run the route again. The values of a settled confirmation are never shown again.',
                'completed' => ['http_status' => $completed->getStatusCode(), 'body' => json_decode((string) $completed->getContent())],
                'replay' => ['http_status' => $replay->getStatusCode(), 'body' => json_decode((string) $replay->getContent())],
                'host_validation_error' => ['http_status' => $rejected->getStatusCode(), 'body' => json_decode((string) $rejected->getContent())],
            ]))."\n",
        ];

        foreach ($generated as $name => $contents) {
            if ($this->regenerate()) {
                file_put_contents($this->examples($name), $contents);
            }

            self::assertSame((string) file_get_contents($this->examples($name)), $contents, 'examples/'.$name.' is stale: run `composer examples`');
        }

        // The sign-off kept the tests box open, the chat result has the HTTP shape, and the completed one holds no values.
        self::assertFalse($tool['review']['write_signoff']['tests']);
        self::assertSame('pending_confirmation', $seen['status']);
        self::assertArrayNotHasKey('id', $seen);
        self::assertSame([], (array) $completed->json('confirmation.payload'));

        foreach (array_merge(array_keys($generated), ['writes/overrides.json']) as $name) {
            self::assertDoesNotMatchRegularExpression('#/home/|/tmp/|/Users/|[A-Z]:\\\\#', (string) file_get_contents($this->examples($name)), $name.' leaks a local path');
            self::assertStringNotContainsString($first, (string) file_get_contents($this->examples($name)));
            self::assertStringNotContainsString($bad->id, (string) file_get_contents($this->examples($name)));
        }
    }

    /**
     * examples/guardrails/: a user's daily token budget runs out in the middle of a chat (HTTP 200 with a `guardrail`
     * key, no tool ran), the next request is refused before any model call (429 + Retry-After), `ai:usage --json`
     * shows the counter, and a large tool set is ranked down to the tools the conversation needs. A fixed clock and a
     * fake model with fixed usage; nothing here depends on the framework version.
     */
    public function test_the_guardrails_example_is_what_the_current_engine_produces(): void
    {
        Carbon::setTestNow('2026-12-10T10:00:00Z');
        $this->beforeApplicationDestroyed(static fn () => Carbon::setTestNow());

        $config = $this->app['config'];
        $config->set('app.url', 'http://localhost');
        $config->set('cache.default', 'array');
        $config->set('ai-assistant.http.enabled', true);
        $config->set('ai-assistant.http.middleware', ['web', 'auth']);
        $config->set('ai-assistant.tools.auto_enable_reads', true);
        $config->set('ai-assistant.budgets.per_user_daily', 3000);

        Route::group([], dirname(__DIR__, 2).'/routes/ai-assistant.php');
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->app['router']->getRoutes()->refreshActionLookups();

        self::assertSame(0, Artisan::call('ai:discover', ['--path' => $this->gatewayShopPath(), '--source' => 'runtime', '--format' => 'json', '--output' => $this->dir, '--no-traces' => true, '--fresh' => true]));
        self::assertSame(0, Artisan::call('ai:publish-tools'));

        $chatId = '00000000-0000-4000-8000-000000000000';
        $question = 'What is the status of my last order?';
        $usages = [];
        Event::listen(UsageRecorded::class, static function (UsageRecorded $e) use (&$usages): void {
            $usages[] = $e->record;
        });

        // 1. The model asks for a tool; the budget cannot pay for the next call, so the tool never runs.
        $llm = new FakeLlmProvider([
            LlmResponse::toolUse([['id' => 'toolu_example', 'name' => 'get_order', 'input' => ['order' => $this->aliceOrder->id]]], null, ['input_tokens' => 1000, 'output_tokens' => 200]),
        ]);
        $this->app->instance(LlmProvider::class, $llm);

        $mid = $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => $question]]]);
        $mid->assertOk();
        self::assertSame('budget_exceeded', $mid->json('guardrail.status'));
        self::assertSame([['name' => 'get_order', 'status' => 'budget_exceeded']], $mid->json('tool_calls'));
        self::assertCount(1, $llm->requests, 'no second model call');
        self::assertSame(1, count($usages));
        $midBody = $mid->json();
        $midBody['chat_id'] = $chatId;

        // 2. Same user, same day: refused before anything is sent.
        $llm2 = new FakeLlmProvider([]);
        $this->app->instance(LlmProvider::class, $llm2);
        $refused = $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => $question]]]);
        $refused->assertStatus(429);
        self::assertSame([], $llm2->requests, 'nothing was sent to the model');
        self::assertSame('50400', $refused->headers->get('Retry-After'));

        // 3. What an operator sees.
        self::assertSame(0, Artisan::call('ai:usage', ['--user' => (string) $this->alice->id, '--json' => true]));
        $status = json_decode(Artisan::output(), true);
        self::assertSame(1200, $status['scopes']['user']['used']);
        self::assertSame($this->alice->id, 1, 'the example command line says --user=1');

        // 4. Ranking: 120 tools published, 6 offered per model call.
        $this->addTools(...RankingCatalog::tools());
        $config->set('ai-assistant.budgets.per_user_daily', 0);
        $config->set('ai-assistant.tools.ranking.max_tools', 6);
        $config->set('ai-assistant.tools.ranking.keywords', ['erp.refund_list' => ['استرداد', 'مستردات']]);

        $ranked = [];
        $hidden = null;
        foreach ([
            'show my invoices' => null,
            'أريد تحميل الفاتورة' => null,
            'أريد رؤية المستردات' => null,
            'show my invoices (a tool that was not offered)' => 'erp_supplier_history',
        ] as $text => $call) {
            $script = $call === null
                ? [LlmResponse::text('ok')]
                : [LlmResponse::toolUse([['id' => 'toolu_example', 'name' => $call, 'input' => []]]), LlmResponse::text('I cannot do that with the tools I have right now.')];
            $llm = new FakeLlmProvider($script);
            $this->app->instance(LlmProvider::class, $llm);

            $result = AiAssistant::chat([['role' => 'user', 'content' => $call === null ? $text : 'show my invoices']], $this->alice);
            $offered = array_map(static fn ($t): string => $t->name, $llm->requests[0]->tools);

            if ($call !== null) {
                self::assertNotContains($call, $offered);
                self::assertSame('unknown_tool', $result->toolCalls[0]['status']);
                $hidden = [
                    'model_called' => $call,
                    'status' => $result->toolCalls[0]['status'],
                    'tool_result_seen_by_the_model' => json_decode((string) end($llm->requests[1]->messages)->content[0]['content'], true),
                ];

                continue;
            }

            self::assertStringContainsString(SystemPrompt::RANKING_RULE, $llm->requests[0]->system);
            $record = end($usages);
            self::assertTrue($record['ranked']);
            $ranked[] = ['question' => $text, 'tools_available' => $record['tools_available'], 'tools_offered' => $offered];
        }

        self::assertCount(1 + 4, $usages);
        self::assertSame(6, $usages[1]['tools_offered']);
        self::assertGreaterThan(120, $usages[1]['tools_available']);

        $encode = static fn (array $data): string => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        $generated = [
            'guardrails/chat-budget-exceeded.json' => $encode([
                'note' => 'Real output of the package with budgets.per_user_daily = 3000 and a fixed clock (2026-12-10 10:00 UTC). The model asked for a tool after the first call used 1200 tokens; the next call could not be afforded, so no tool ran and the chat stopped with budget_exceeded. HTTP 200: the usual body plus a `guardrail` key (scope is `user` or `shared`, retry_after in seconds). Only the model\'s turn is scripted (a fake model with fixed usage).',
                'question' => $question,
                'http_status' => 200,
                'response' => $midBody,
            ]),
            'guardrails/http-429.json' => $encode([
                'note' => 'Real output of the package: the same user asks again the same day. The reservation for the next model call is refused before anything is sent, so the answer is HTTP 429 with a Retry-After header (seconds until the next budget day starts: midnight UTC, here 14 hours after the fixed clock).',
                'http_status' => $refused->getStatusCode(),
                'headers' => ['Retry-After' => $refused->headers->get('Retry-After')],
                'body' => json_decode((string) $refused->getContent()),
            ]),
            'guardrails/usage-status.json' => $encode([
                'note' => 'Real output of `php artisan ai:usage --user=1 --json` right after the two requests above. `used` is what the provider reported for the one call that was made (1000 input + 200 output tokens); `limit` 0 would mean unlimited. Tenant and global scopes appear only when they are configured.',
                'command' => 'php artisan ai:usage --user=1 --json',
                'output' => $status,
            ]),
            'guardrails/ranking.json' => $encode([
                'note' => 'Real output of the package with 120 catalog tools plus the shop\'s own published tools and tools.ranking.max_tools = 6 (the default is 40; the budget is off for this part). `tools_available` is every tool the user could be offered, `tools_offered` what was sent. Tools are chosen locally from the user\'s own messages (BM25, English and Arabic) and sent in manifest order; the system prompt gains one line. Keywords: `erp.refund_list` has ranking-only keywords in Arabic (never sent to the model). A tool that exists but was not offered answers unknown_tool, exactly like a name that does not exist. Only the model\'s turns are scripted.',
                'config' => ['tools.ranking.max_tools' => 6, 'tools.ranking.keywords' => ['erp.refund_list' => ['استرداد', 'مستردات']]],
                'system_prompt_note' => SystemPrompt::RANKING_RULE,
                'conversations' => $ranked,
                'tool_that_was_not_offered' => $hidden,
            ]),
        ];

        foreach ($generated as $name => $contents) {
            if ($this->regenerate()) {
                @mkdir($this->examples('guardrails'), 0755, true);
                file_put_contents($this->examples($name), $contents);
            }

            self::assertSame((string) file_get_contents($this->examples($name)), $contents, 'examples/'.$name.' is stale: run `composer examples`');
            self::assertDoesNotMatchRegularExpression('#/home/|/tmp/|/Users/|[A-Z]:\\\\#', $contents, $name.' leaks a local path');
        }
    }

    /**
     * examples/destructive/: a deletion signed off through the review API (`ai:review enable --destructive`), the
     * destructive tool entry of a real publish, a chat that only proposes (a card with the target field and the host's
     * label), the 423 answer while the password confirmation is missing, the completed confirmation after it, and the
     * audit lines, among them a `destructive_blocked` (a model hook tried to hard-delete a note while the address was
     * deleted). A fixed clock, a fake model, placeholder ids; nothing here depends on the framework version.
     */
    public function test_the_destructive_example_is_what_the_current_engine_produces(): void
    {
        Carbon::setTestNow('2026-12-10T10:00:00Z');
        $this->beforeApplicationDestroyed(static fn () => Carbon::setTestNow());

        $config = $this->app['config'];
        $config->set('app.url', 'http://localhost');
        $config->set('cache.default', 'array');
        $config->set('ai-assistant.tools.allow_writes', true);
        $config->set('ai-assistant.tools.allow_destructive', true);
        $config->set('ai-assistant.audit.enabled', true);
        $config->set('ai-assistant.http.enabled', true);
        $config->set('ai-assistant.http.middleware', ['web', 'auth']);

        // The shop's destructive routes, the package's own routes and a host's `password.confirm` route.
        Route::group([], $this->gatewayShopPath().'/routes/destructive.php');
        Route::group([], dirname(__DIR__, 2).'/routes/ai-assistant.php');
        Route::middleware('web')->get('user/confirm-password', static fn (): string => 'confirm')->name('password.confirm');
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->app['router']->getRoutes()->refreshActionLookups();

        // The host's side: who may run a destructive tool, and a human name for the record on the card.
        Gate::define('ai-assistant.destructive', static fn (User $user): bool => (bool) $user->is_admin);
        $this->alice->forceFill(['is_admin' => true])->save();
        $this->app->bind(DestructiveTargetLabeler::class, static fn (): DestructiveTargetLabeler => new class implements DestructiveTargetLabeler
        {
            public function label(Model $record, Authenticatable $user): ?string
            {
                return $record instanceof Address ? (string) $record->line1 : null;
            }
        });
        $address = Address::create(['user_id' => $this->alice->id, 'line1' => '12 Main Street']);

        self::assertSame(0, Artisan::call('ai:discover', ['--path' => $this->gatewayShopPath(), '--source' => 'runtime', '--format' => 'json', '--output' => $this->dir, '--no-traces' => true, '--fresh' => true]));

        $slug = 'shop_destructive.destroy_address';

        if ($this->regenerate()) {
            @unlink($this->overridesPath());
            $this->manager()->enable($slug, new ReviewActor('jane', ReviewActor::SOURCE_CLI, false), null, 'Users may archive their own saved addresses; AddressPolicy@delete is checked in the controller; restorable by support (OPS-120).', true);

            $data = json_decode((string) file_get_contents($this->overridesPath()), true);
            foreach ($data['overrides'] as $name => $override) {
                $data['overrides'][$name]['reviewed_at'] = '2026-12-10T10:00:00Z';
            }
            @mkdir($this->examples('destructive'), 0755, true);
            file_put_contents($this->examples('destructive/overrides.json'), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        }

        copy($this->examples('destructive/overrides.json'), $this->overridesPath());
        self::assertSame(0, Artisan::call('ai:publish-tools', ['--strict' => true]), 'destructive/overrides.json must publish without findings');

        $manifest = $this->manifestArray();
        $tools = array_column($manifest['tools'], null, 'slug');
        self::assertSame([$slug], array_keys($tools));
        $tool = $tools[$slug];
        self::assertTrue(ToolManifest::load($this->manifestPath(), ToolManifest::configuredKey())->tool($tool['name'])->isDestructive());

        $chatId = '00000000-0000-4000-8000-000000000000';
        $id1 = '7c2e9a41d05b4e8fa3169d8b5c0e72a1';
        $id2 = 'e40b8d17a9c64f23b1d5072c8e96a3f4';
        $swap = [];
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $question = 'Please delete my old address.';

        $llm = new FakeLlmProvider([
            LlmResponse::toolUse([['id' => 'toolu_example', 'name' => $tool['name'], 'input' => ['address' => $address->id]]]),
            LlmResponse::text('I asked you to confirm deleting this address. It is not deleted until you confirm with your password.'),
        ]);
        $this->app->instance(LlmProvider::class, $llm);

        $http = $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => $question]]]);
        $http->assertOk();
        $chat = $http->json();
        $first = $chat['pending_confirmations'][0]['id'];
        $swap[$chat['chat_id']] = $chatId;
        $swap[$first] = $id1;
        self::assertNull(Address::find($address->id)->deleted_at, 'the chat run changed nothing');
        self::assertSame('destructive', $chat['pending_confirmations'][0]['kind']);
        $seen = json_decode((string) end($llm->requests[1]->messages)->content[0]['content'], true);

        // No password confirmation yet: 423, and the record stays pending.
        $needsPassword = $this->actingAs($this->alice)->withHeaders($headers)->postJson('/ai-assistant/confirmations/'.$first);
        $needsPassword->assertStatus(423);
        self::assertNull(Address::find($address->id)->deleted_at);

        // After the password: the real DELETE runs, the row is archived (soft-deleted).
        $session = ['auth.password_confirmed_at' => Carbon::now()->getTimestamp() - 30];
        $done = $this->actingAs($this->alice)->withSession($session)->withHeaders($headers)->postJson('/ai-assistant/confirmations/'.$first);
        $done->assertOk();
        self::assertSame('yes', $done->json('performed'));
        self::assertNotNull(Address::withTrashed()->find($address->id)->deleted_at);

        // A second deletion whose model hook tries to hard-delete a note: blocked before any SQL, the tool is suspended.
        $note = Note::create(['user_id' => $this->alice->id, 'body' => 'keep me']);
        $other = Address::create(['user_id' => $this->alice->id, 'line1' => '7 Side Road']);
        Address::deleting(static function () use ($note): void {
            Note::find($note->id)->forceDelete();
        });
        $bad = AiAssistant::confirmations()->propose($tool['name'], ['address' => $other->id], GuardAuthContext::for($this->alice, 'web'), $chatId);
        $swap[$bad->id] = $id2;
        $blocked = $this->actingAs($this->alice)->withSession($session)->withHeaders($headers)->postJson('/ai-assistant/confirmations/'.$bad->id);
        $blocked->assertOk();
        self::assertNotNull(Note::find($note->id), 'the note survived');
        self::assertNull(Address::find($other->id)->deleted_at, 'the second address was not deleted');

        $audit = [];
        foreach (explode("\n", (string) file_get_contents($this->dir.'/audit.log')) as $line) {
            foreach (['write_proposed', 'write_confirmed', 'write_executed', 'destructive_blocked'] as $name) {
                if (str_contains($line, 'ai_assistant.'.$name.' ')) {
                    $json = substr($line, (int) strpos($line, '{'));
                    $context = json_decode(substr($json, 0, (int) strrpos($json, '}') + 1), true);
                    self::assertIsArray($context);
                    $audit[$context['confirmation_id'] ?? ''][$name] = $context;
                }
            }
        }

        $a = $audit[$first] ?? [];
        $b = $audit[$bad->id] ?? [];
        self::assertSame(['write_proposed', 'write_confirmed', 'write_executed'], array_keys($a));
        self::assertSame(['write_proposed', 'write_confirmed', 'destructive_blocked', 'write_executed'], array_keys($b));
        $a['write_executed']['duration_ms'] = 0; // the only value that depends on the machine
        $b['write_executed']['duration_ms'] = 0;

        // Objects, not arrays: an empty `payload` stays {} exactly as the endpoint sends it.
        $encode = static fn (array $data): string => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $fix = static fn (string $json): string => strtr($json, $swap);

        $generated = [
            'destructive/destructive-tool.json' => $fix($encode([
                'note' => 'The destructive tool entry of a real ai:publish-tools run (tools.allow_writes and tools.allow_destructive on, audit on) for shop_destructive.destroy_address, signed off in overrides.json with --destructive. `kind: "destructive"`, `method: "DELETE"`, path parameters only, `binding.soft_delete` (the proven model) and `review.destructive_signoff` always go together. manifest_hash is an HMAC keyed with a throwaway test key: a SAMPLE that will not verify in your app.',
                'manifest_hash' => $manifest['manifest_hash'],
                'tool' => $tool,
            ]))."\n",
            'destructive/chat-pending.json' => $fix($encode([
                'note' => 'Real output of the package. The user asked to delete an address and the model proposed it: nothing was deleted. The card carries a `target` field (the model and key, plus the label that the host\'s DestructiveTargetLabeler returned for the record the package loaded itself), `requires_password_confirmation` and `password_confirmed` (live). Only the model\'s reply text is scripted (a fake model); the ids are fixed placeholders (real ones are random).',
                'question' => $question,
                'tool_result_seen_by_the_model' => $seen,
                'response' => $chat,
            ]))."\n",
            'destructive/confirm-423.json' => $fix($encode([
                'note' => 'Real answer of POST /ai-assistant/confirmations/{id} when the user has not re-entered their password within `destructive.password_timeout` (900 s). The confirmation stays pending: send the user to `password_confirm_url`, then post the same confirm again. `password_confirm_url` is route(destructive.password_confirm_route) and is null when the host has no such route.',
                'http_status' => $needsPassword->getStatusCode(),
                'body' => json_decode((string) $needsPassword->getContent()),
            ]))."\n",
            'destructive/confirm-result.json' => $fix($encode([
                'note' => 'Real answer of the same confirm after the password was confirmed 30 seconds earlier (session key auth.password_confirmed_at). Your DELETE route ran once; the row was soft-deleted. As for writes, whatever the host route answered is HTTP 200 here, with `result` and `performed`; the values of a settled confirmation are never shown again.',
                'http_status' => $done->getStatusCode(),
                'body' => json_decode((string) $done->getContent()),
            ]))."\n",
            'destructive/audit-lines.json' => $fix($encode([
                'note' => 'Real audit lines (context of the log line, on audit.channel) of two deletions. First: proposed, confirmed (with the age of the password confirmation) and executed (duration_ms is fixed to 0 here). Second: a model hook tried to forceDelete() a note while the address was deleted; the sentinel threw before any SQL, wrote `ai_assistant.destructive_blocked` (warning) and suspended the tool, and the host answered 500 (`server_error`, `performed: unknown`). `target_key` is the plain key of the deleted record (destructive.log_target_key).',
                'deletion' => $a,
                'blocked_deletion' => $b,
            ]))."\n",
        ];

        foreach ($generated as $name => $contents) {
            if ($this->regenerate()) {
                file_put_contents($this->examples($name), $contents);
            }

            self::assertSame((string) file_get_contents($this->examples($name)), $contents, 'examples/'.$name.' is stale: run `composer examples`');
        }

        // The sign-off kept the tests box as discovery found it, the card has the target field and the 423 the machine-readable keys.
        self::assertSame('destructive', $tool['kind']);
        self::assertSame('DELETE', $tool['binding']['method']);
        self::assertSame('pending_confirmation', $seen['status']);
        self::assertArrayNotHasKey('id', $seen);
        self::assertSame('target', $chat['pending_confirmations'][0]['fields'][0]['name']);
        self::assertSame('password_confirmation_required', $needsPassword->json('status'));
        self::assertSame($first, $needsPassword->json('confirmation_id'));
        self::assertSame([], (array) $done->json('confirmation.payload'));

        foreach (array_merge(array_keys($generated), ['destructive/overrides.json']) as $name) {
            $contents = (string) file_get_contents($this->examples($name));
            self::assertDoesNotMatchRegularExpression('#/home/|/tmp/|/Users/|[A-Z]:\\\\#', $contents, $name.' leaks a local path');
            self::assertStringNotContainsString($first, $contents);
            self::assertStringNotContainsString($bad->id, $contents);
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
