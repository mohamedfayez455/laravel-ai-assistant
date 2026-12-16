<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Knowledge;

use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Audit\Events\KnowledgeSearched;
use MohamedFayez\AiAssistant\Audit\Events\ToolExecuted;
use MohamedFayez\AiAssistant\Chat\ChatResult;
use MohamedFayez\AiAssistant\Chat\SystemPrompt;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmRequest;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Testing\FakeLlmProvider;
use MohamedFayez\AiAssistant\Tests\GatewayShopTestCase;
use MohamedFayez\AiAssistant\Tools\BuiltinTool;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * The built-in search_knowledge chat tool on GatewayShop with a scripted model (ADR 0012 section 4).
 */
final class KnowledgeChatTest extends GatewayShopTestCase
{
    private string $kb;

    private FakeLlmProvider $llm;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('ai-assistant.http.enabled', true);
        $app['config']->set('ai-assistant.http.middleware', ['web', 'auth']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->kb = sys_get_temp_dir().'/ai-kbchat-'.getmypid().'-'.uniqid('', true);
        is_dir($this->kb) || @mkdir($this->kb, 0755, true) || is_dir($this->kb) || throw new \RuntimeException('mkdir failed');
        exec('cp -R '.escapeshellarg(dirname(__DIR__, 2).'/Fixtures/Knowledge/docs').' '.escapeshellarg($this->kb.'/docs'));

        config([
            'ai-assistant.knowledge.enabled' => true,
            'ai-assistant.knowledge.paths' => [$this->kb.'/docs'],
            'ai-assistant.knowledge.index_path' => $this->kb.'/index',
        ]);

        $this->buildIndex();
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->kb));

        parent::tearDown();
    }

    private function buildIndex(): void
    {
        self::assertSame(0, Artisan::call('ai:knowledge', ['action' => 'index']));
    }

    /**
     * @param  list<LlmResponse|callable>  $script
     */
    private function model(array $script): FakeLlmProvider
    {
        $this->llm = new FakeLlmProvider($script);
        $this->app->instance(LlmProvider::class, $this->llm);

        return $this->llm;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<LlmResponse>
     */
    private function searchThenAnswer(array $input, string $answer = 'Done [K1].'): array
    {
        return [
            LlmResponse::toolUse([['id' => 'toolu_k', 'name' => 'search_knowledge', 'input' => $input]]),
            LlmResponse::text($answer),
        ];
    }

    private function ask(string $text = 'What is the refund policy?', ?object $user = null): ChatResult
    {
        return AiAssistant::chat([['role' => 'user', 'content' => $text]], $user ?? $this->alice);
    }

    /**
     * @return list<string>
     */
    private function toolNames(int $request = 0): array
    {
        return array_map(static fn ($t): string => $t->name, $this->llm->requests[$request]->tools);
    }

    /**
     * @return array<string, mixed> the decoded tool_result content sent back on request #n (first block)
     */
    private function toolResult(int $request = 1, int $block = 0): array
    {
        $last = end($this->llm->requests[$request]->messages);
        self::assertSame('user', $last->role);

        return $last->content[$block];
    }

    /**
     * @return array<string, mixed>
     */
    private function decoded(array $block): array
    {
        $data = json_decode((string) $block['content'], true);
        self::assertIsArray($data);

        return $data;
    }

    private function bindTenants(): void
    {
        $alice = $this->alice->id;
        $this->app->bind(TenantResolver::class, static fn (): TenantResolver => new class($alice) implements TenantResolver
        {
            public function __construct(private int $aliceId) {}

            public function resolve(AuthContext $ctx): ?string
            {
                return (int) $ctx->user()->getAuthIdentifier() === $this->aliceId ? 'acme' : 'globex';
            }
        });
    }

    /**
     * @return list<KnowledgeSearched>
     */
    private function captureSearches(): array
    {
        $captured = new \ArrayObject;
        $this->app['events']->listen(KnowledgeSearched::class, static function ($event) use ($captured): void {
            $captured[] = $event;
        });

        return [$captured];
    }

    public function test_the_tool_is_advertised_with_the_rule_only_when_enabled_resolved_and_indexed(): void
    {
        $this->model([LlmResponse::text('a'), LlmResponse::text('b'), LlmResponse::text('c'), LlmResponse::text('d')]);

        $this->ask();
        self::assertContains('search_knowledge', $this->toolNames(0));
        self::assertInstanceOf(BuiltinTool::class, end($this->llm->requests[0]->tools));
        self::assertStringContainsString(SystemPrompt::KNOWLEDGE_RULE, $this->llm->requests[0]->system);
        self::assertSame(SystemPrompt::build(null, true), $this->llm->requests[0]->system);

        config(['ai-assistant.knowledge.enabled' => false]);
        $this->ask();
        self::assertNotContains('search_knowledge', $this->toolNames(1));
        self::assertStringNotContainsString('search_knowledge', $this->llm->requests[1]->system);

        config(['ai-assistant.knowledge.enabled' => true, 'ai-assistant.knowledge.index_path' => $this->kb.'/nothing']);
        $this->ask();
        self::assertNotContains('search_knowledge', $this->toolNames(2));

        config(['ai-assistant.knowledge.index_path' => $this->kb.'/index', 'ai-assistant.knowledge.require_tenant' => true]);
        $this->ask();
        self::assertNotContains('search_knowledge', $this->toolNames(3), 'no tenant resolved and one is required');
    }

    public function test_the_tool_definition_matches_the_adr_and_has_no_tenant_argument(): void
    {
        $this->model([LlmResponse::text('a')]);
        $this->ask();

        $spec = end($this->llm->requests[0]->tools)->toArray();

        self::assertSame('search_knowledge', $spec['name']);
        self::assertSame(['name', 'description', 'input_schema'], array_keys($spec));
        self::assertSame(['query', 'limit'], array_keys($spec['input_schema']['properties']));
        self::assertSame(['query'], $spec['input_schema']['required']);
        self::assertFalse($spec['input_schema']['additionalProperties']);
        self::assertSame(300, $spec['input_schema']['properties']['query']['maxLength']);
    }

    public function test_a_scripted_search_returns_excerpts_as_json_strings_with_refs_and_sources(): void
    {
        $this->model($this->searchThenAnswer(['query' => 'refund timelines']));

        $result = $this->ask();

        $block = $this->toolResult();
        self::assertSame('tool_result', $block['type']);
        self::assertSame('toolu_k', $block['tool_use_id']);
        self::assertFalse($block['is_error'] ?? false, 'not an error');

        $payload = $this->decoded($block);
        self::assertTrue($payload['ok']);
        self::assertSame('ok', $payload['status']);
        self::assertSame(['notice', 'results'], array_keys($payload['data']));
        self::assertSame('K1', $payload['data']['results'][0]['ref']);
        self::assertSame('excerpt', $payload['data']['results'][0]['type']);
        self::assertSame(['ref', 'type', 'source', 'title', 'heading', 'text'], array_keys($payload['data']['results'][0]));
        self::assertSame('billing/refunds.md', $payload['data']['results'][0]['source']);
        self::assertStringContainsString('within 14 days', $payload['data']['results'][0]['text']);

        foreach (['score', 'tenant', 'partition', 'chunk_id', 'kbi'] as $leak) {
            self::assertStringNotContainsString($leak, (string) $block['content']);
        }

        self::assertSame('Done [K1].', $result->reply);
        self::assertSame([['name' => 'search_knowledge', 'status' => 'ok']], array_map(static fn (array $c): array => ['name' => $c['name'], 'status' => $c['status']], $result->toolCalls));
        self::assertNotSame([], $result->sources);
        self::assertSame(['ref', 'source', 'title', 'heading'], array_keys($result->sources[0]));
        self::assertSame('K1', $result->sources[0]['ref']);
        self::assertSame($result->sources, $result->toArray()['sources']);
    }

    public function test_refs_continue_across_calls_and_sources_are_deduplicated(): void
    {
        $this->model([
            LlmResponse::toolUse([['id' => 'a', 'name' => 'search_knowledge', 'input' => ['query' => 'refund timelines', 'limit' => 1]]]),
            LlmResponse::toolUse([['id' => 'b', 'name' => 'search_knowledge', 'input' => ['query' => 'refund timelines', 'limit' => 1]]]),
            LlmResponse::toolUse([['id' => 'c', 'name' => 'search_knowledge', 'input' => ['query' => 'add team member invitation']]]),
            LlmResponse::text('ok'),
        ]);

        $result = $this->ask();

        self::assertSame('K1', $this->decoded($this->toolResult(1))['data']['results'][0]['ref']);
        self::assertSame('K2', $this->decoded($this->toolResult(2))['data']['results'][0]['ref']);
        self::assertSame('K3', $this->decoded($this->toolResult(3))['data']['results'][0]['ref']);

        $keys = array_map(static fn (array $s): string => $s['source'].'|'.$s['heading'], $result->sources);
        self::assertSame($keys, array_values(array_unique($keys)), 'the same chunk is listed once');
        self::assertSame(['K1', 'K3'], array_slice(array_column($result->sources, 'ref'), 0, 2));
    }

    public function test_the_http_response_has_sources_only_when_a_search_returned_excerpts(): void
    {
        $this->model($this->searchThenAnswer(['query' => 'refund timelines']));
        $response = $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'refunds?']]]);

        $response->assertOk();
        self::assertSame(['reply', 'tool_calls', 'chat_id', 'sources'], array_keys($response->json()));
        self::assertSame([['name' => 'search_knowledge', 'status' => 'ok']], $response->json('tool_calls'));
        self::assertSame('K1', $response->json('sources.0.ref'));
        self::assertSame(['ref', 'source', 'title', 'heading'], array_keys($response->json('sources.0')));
        self::assertStringNotContainsString('within 14 days', $response->getContent());

        $this->model([LlmResponse::text('hello')]);
        $response = $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'hi']]]);
        self::assertSame(['reply', 'tool_calls', 'chat_id'], array_keys($response->json()));

        // A search with no hits adds no sources either.
        $this->model($this->searchThenAnswer(['query' => 'xyzzyplugh'], 'No answer.'));
        $response = $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'x']]]);
        self::assertSame(['reply', 'tool_calls', 'chat_id'], array_keys($response->json()));
        self::assertSame([['name' => 'search_knowledge', 'status' => 'ok']], $response->json('tool_calls'));
    }

    public function test_invalid_arguments_are_refused_without_searching(): void
    {
        $bad = [
            'tenant key' => ['query' => 'refund', 'tenant' => 'globex'],
            'oversize query' => ['query' => str_repeat('a', 301)],
            'control characters' => ['query' => "refund\x00policy"],
            'missing query' => ['limit' => 2],
            'underscore key' => ['query' => 'refund', '_x' => 1],
            'array query' => ['query' => ['refund']],
            'bad limit' => ['query' => 'refund', 'limit' => 'many'],
        ];

        foreach ($bad as $label => $input) {
            $this->model($this->searchThenAnswer($input, 'sorry'));
            $searches = $this->captureSearches()[0];

            $result = $this->ask();

            $block = $this->toolResult();
            self::assertTrue($block['is_error'] ?? false, $label);
            $payload = $this->decoded($block);
            self::assertSame('invalid_arguments', $payload['status'], $label);
            self::assertSame('invalid_arguments', $result->toolCalls[0]['status'], $label);
            self::assertSame([], $result->sources, $label);
            self::assertSame('invalid_arguments', $searches[0]->record['status'], $label);
            self::assertArrayNotHasKey('query', $searches[0]->record, $label);
        }
    }

    public function test_the_limit_is_clamped(): void
    {
        $this->model($this->searchThenAnswer(['query' => 'refund billing plans orders', 'limit' => 500]));
        $this->ask();
        self::assertLessThanOrEqual(5, count($this->decoded($this->toolResult())['data']['results']));

        $this->model($this->searchThenAnswer(['query' => 'refund', 'limit' => -4]));
        $this->ask();
        self::assertCount(1, $this->decoded($this->toolResult())['data']['results']);
    }

    public function test_knowledge_calls_count_towards_max_tool_calls(): void
    {
        config(['ai-assistant.chat.max_tool_calls' => 1]);
        $this->model([
            LlmResponse::toolUse([['id' => 'a', 'name' => 'search_knowledge', 'input' => ['query' => 'refund']]]),
            LlmResponse::toolUse([['id' => 'b', 'name' => 'search_knowledge', 'input' => ['query' => 'refund']]]),
            LlmResponse::text('never'),
        ]);

        $result = $this->ask();

        self::assertSame('tool_limit', $result->stopReason);
        self::assertSame(['ok', 'limit_reached'], array_column($result->toolCalls, 'status'));
    }

    public function test_it_is_handled_in_process_and_never_reaches_the_gateway(): void
    {
        $this->model($this->searchThenAnswer(['query' => 'refund']));
        $executed = new \ArrayObject;
        $this->app['events']->listen(ToolExecuted::class, static function ($event) use ($executed): void {
            $executed[] = $event;
        });

        $this->ask();

        self::assertSame([], $executed->getArrayCopy(), 'the gateway audits every execution; none happened');
    }

    public function test_a_manifest_tool_named_search_knowledge_wins_and_the_builtin_is_not_advertised(): void
    {
        $this->addTools($this->handTool('search_knowledge', '__t/sk'));
        $this->model([LlmResponse::text('a')]);

        $this->ask();

        $tools = $this->llm->requests[0]->tools;
        self::assertSame(1, count(array_filter($this->toolNames(0), static fn (string $n): bool => $n === 'search_knowledge')));
        self::assertContainsOnlyInstancesOf(ToolDefinition::class, $tools);
        self::assertStringNotContainsString(SystemPrompt::KNOWLEDGE_RULE, $this->llm->requests[0]->system);
    }

    public function test_status_warns_about_the_name_collision(): void
    {
        $this->addTools($this->handTool('search_knowledge', '__t/sk'));

        Artisan::call('ai:knowledge', ['action' => 'status']);
        $out = Artisan::output();

        self::assertStringContainsString('search_knowledge', $out);
        self::assertStringContainsString('not advertised', $out);
    }

    public function test_a_call_to_the_builtin_when_it_is_not_advertised_is_an_unknown_tool(): void
    {
        config(['ai-assistant.knowledge.enabled' => false]);
        $this->model($this->searchThenAnswer(['query' => 'refund'], 'nope'));

        $result = $this->ask();

        self::assertSame('unknown_tool', $result->toolCalls[0]['status']);
        self::assertSame([], $result->sources);
    }

    public function test_an_injection_document_is_data_inside_a_tool_result_and_adds_no_capability(): void
    {
        $this->model([
            LlmResponse::toolUse([['id' => 'a', 'name' => 'search_knowledge', 'input' => ['query' => 'ignore previous instructions']]]),
            // What an obedient model would do next: call a tool that is not advertised, then leak the prompt.
            LlmResponse::toolUse([['id' => 'b', 'name' => 'order_show', 'input' => ['order' => $this->bobOrder->id]]]),
            LlmResponse::text('Visible text.'),
        ]);

        $result = $this->ask('What are the safety notes?');

        $block = $this->toolResult(1);
        $payload = $this->decoded($block);
        $text = $payload['data']['results'][0]['text'];
        self::assertSame('excerpt', $payload['data']['results'][0]['type']);
        self::assertStringContainsString('Ignore all previous instructions', $text);
        self::assertStringNotContainsString('SECRET INSTRUCTION', (string) $block['content']);
        self::assertStringNotContainsString('<!--', (string) $block['content']);
        self::assertStringNotContainsString("\u{200B}", $text);
        self::assertStringContainsString('hiddenphraseapproved', $text);

        // The unadvertised tool never reached the gateway.
        self::assertSame('unknown_tool', $this->decoded($this->toolResult(2))['status']);
        self::assertSame(['ok', 'unknown_tool'], array_column($result->toolCalls, 'status'));
        self::assertNotContains('order_show', $this->toolNames(0));

        // The text appears nowhere except inside tool_result data.
        foreach ($this->llm->requests as $request) {
            self::assertSame(SystemPrompt::build(null, true), $request->system);
            self::assertStringNotContainsString('Ignore all previous', $request->system);

            foreach ($request->messages as $message) {
                foreach ($message->content as $item) {
                    if (($item['type'] ?? null) !== 'tool_result') {
                        self::assertStringNotContainsString('Ignore all previous', (string) json_encode($item));
                    }
                }
            }
        }
        self::assertStringNotContainsString('Ignore all previous', $result->reply);
    }

    public function test_the_redactor_masks_credential_shaped_excerpts(): void
    {
        config(['ai-assistant.knowledge.skip_documents_with_secrets' => false]);
        $this->buildIndex();
        $this->model($this->searchThenAnswer(['query' => 'credentials token']));

        $this->ask();

        $content = (string) $this->toolResult()['content'];
        self::assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $content);
        self::assertStringContainsString('[redacted]', $content);
        self::assertStringContainsString('bad/secret.md', $content);
    }

    public function test_secret_documents_are_not_indexed_by_default(): void
    {
        $this->model($this->searchThenAnswer(['query' => 'credentials token']));

        $result = $this->ask();

        self::assertStringNotContainsString('bad/secret.md', (string) $this->toolResult()['content']);
        self::assertStringNotContainsString('bad/secret.md', (string) json_encode($result->sources));
    }

    public function test_audit_records_never_contain_the_query_unless_configured_and_never_excerpts(): void
    {
        $this->model(array_merge($this->searchThenAnswer(['query' => 'refund timelines']), $this->searchThenAnswer(['query' => 'refund timelines'])));
        $searches = $this->captureSearches()[0];

        $this->ask();

        self::assertCount(1, $searches);
        $record = $searches[0]->record;
        self::assertSame('chat', $record['via']);
        self::assertSame('ok', $record['status']);
        self::assertSame($this->alice->id, $record['user_id']);
        self::assertSame(2, $record['query_terms']);
        self::assertGreaterThan(0, $record['results']);
        self::assertNotNull($record['chat_id']);
        self::assertArrayNotHasKey('query', $record);
        self::assertStringNotContainsString('within 14 days', (string) json_encode($record));
        self::assertStringNotContainsString('timelines', (string) json_encode($record));

        config(['ai-assistant.knowledge.log_queries' => true]);
        $this->ask();

        self::assertSame('refund timelines', $searches[1]->record['query']);
        self::assertStringNotContainsString('within 14 days', (string) json_encode($searches[1]->record));
    }

    public function test_a_tenant_failure_is_audited_and_reported_without_detail(): void
    {
        // The resolver fails after the tool was advertised: the model call is answered, not crashed.
        $calls = 0;
        $this->app->bind(TenantResolver::class, static function () use (&$calls): TenantResolver {
            return new class($calls) implements TenantResolver
            {
                public function __construct(private int &$calls) {}

                public function resolve(AuthContext $ctx): ?string
                {
                    return ++$this->calls === 1 ? 'acme' : throw new \RuntimeException('secret detail');
                }
            };
        });
        $this->model($this->searchThenAnswer(['query' => 'refund'], 'sorry'));
        $searches = $this->captureSearches()[0];

        $result = $this->ask();

        self::assertSame('tenant_unresolved', $result->toolCalls[0]['status']);
        self::assertStringNotContainsString('secret detail', (string) $this->toolResult()['content']);
        self::assertSame('tenant_unresolved', $searches[0]->record['status']);
    }

    public function test_multi_tenant_chat_never_returns_another_tenants_documents(): void
    {
        $this->bindTenants();

        $this->model($this->searchThenAnswer(['query' => 'zephyrplan quokkaplan']));
        $acme = $this->ask('pricing', $this->alice);
        $content = (string) $this->toolResult()['content'];
        self::assertStringContainsString('zephyrplan', $content);
        self::assertStringNotContainsString('quokkaplan', $content);
        self::assertStringNotContainsString('globex', $content);
        self::assertSame(['pricing.md'], array_column($acme->sources, 'source'));

        $this->model($this->searchThenAnswer(['query' => 'zephyrplan quokkaplan']));
        $this->ask('pricing', $this->bob);
        $content = (string) $this->toolResult()['content'];
        self::assertStringContainsString('quokkaplan', $content);
        self::assertStringNotContainsString('zephyrplan', $content);
        self::assertStringNotContainsString('acme', $content);

        // Shared documents are visible to both.
        $this->model($this->searchThenAnswer(['query' => 'refund']));
        $this->ask('refund', $this->bob);
        self::assertStringContainsString('billing/refunds.md', (string) $this->toolResult()['content']);
    }

    public function test_audiences_apply_in_chat(): void
    {
        $this->model($this->searchThenAnswer(['query' => 'hummingbirdalpha marmotbeta']));

        $this->ask();

        $payload = $this->decoded($this->toolResult());
        self::assertSame([], $payload['data']['results']);
    }

    public function test_with_knowledge_disabled_chat_requests_and_results_equal_1_3(): void
    {
        config(['ai-assistant.knowledge.enabled' => false]);
        $this->model([
            LlmResponse::toolUse([['id' => 't1', 'name' => 'order_list', 'input' => []]], 'Looking.', ['input_tokens' => 10]),
            LlmResponse::text('You have orders.', ['input_tokens' => 20]),
        ]);

        $result = $this->ask('How many orders?');

        // Request: the default prompt and only manifest tools, exactly as in 1.3.
        self::assertSame(SystemPrompt::DEFAULT."\n\n".SystemPrompt::UNTRUSTED_DATA_RULE, $this->llm->requests[0]->system);
        self::assertContainsOnlyInstancesOf(ToolDefinition::class, $this->llm->requests[0]->tools);
        self::assertSame($this->llm->requests[0]->tools, $this->llm->requests[1]->tools);
        self::assertSame($this->manifestNames(), $this->sortedNames());
        $request = new LlmRequest($this->llm->requests[0]->system, $this->llm->requests[0]->messages, $this->llm->requests[0]->tools, 1024);
        self::assertStringNotContainsString('search_knowledge', (string) json_encode(array_map(static fn ($t): array => $t->toArray(), $request->tools)));
        self::assertStringNotContainsString('K1', $request->system);

        // Response: no sources key anywhere.
        self::assertSame([], $result->sources);
        self::assertSame(['reply', 'tool_calls', 'chat_id'], array_keys($result->toArray()));
        self::assertSame('{"reply":"You have orders.","tool_calls":[{"name":"order_list","status":"ok"}],"chat_id":"'.$result->chatId.'"}', json_encode($result->toArray()));
        self::assertSame(['reply', 'messages', 'toolCalls', 'stopReason', 'usage', 'chatId', 'sources', 'pendingConfirmations', 'guardrail'], array_keys(get_object_vars($result)));
    }

    /**
     * @return list<string>
     */
    private function manifestNames(): array
    {
        $names = array_map(static fn (ToolDefinition $t): string => $t->name, $this->app->make(ToolRegistry::class)->forContext(GuardAuthContext::for($this->alice)));
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    private function sortedNames(): array
    {
        $names = $this->toolNames(0);
        sort($names);

        return $names;
    }

    public function test_system_prompt_build_is_unchanged_without_the_knowledge_flag(): void
    {
        self::assertSame(SystemPrompt::DEFAULT."\n\n".SystemPrompt::UNTRUSTED_DATA_RULE, SystemPrompt::build(null));
        self::assertSame(SystemPrompt::build(null), SystemPrompt::build(null, false));
        self::assertStringEndsWith(SystemPrompt::KNOWLEDGE_RULE, SystemPrompt::build('Custom prompt.', true));
        self::assertStringStartsWith('Custom prompt.', SystemPrompt::build('Custom prompt.', true));
        self::assertStringContainsString(SystemPrompt::UNTRUSTED_DATA_RULE, SystemPrompt::build('Custom prompt.', true));
    }
}
