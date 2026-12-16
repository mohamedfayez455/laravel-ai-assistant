<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Guardrails;

use MohamedFayez\AiAssistant\Chat\SystemPrompt;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeTool;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Tests\GuardrailsTestCase;
use MohamedFayez\AiAssistant\Tests\Support\RankingCatalog;

/**
 * Tool ranking inside the chat loop (ADR 0014 section 8) on GatewayShop plus the 120-tool fixture.
 */
final class ToolRankingChatTest extends GuardrailsTestCase
{
    /** @var \ArrayObject<int, int> */
    private \ArrayObject $hits;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hits = new \ArrayObject;
        $hits = $this->hits;
        $this->addRoute('__t/count', static function () use ($hits) {
            $hits[] = 1;

            return response()->json(['ok' => true]);
        });
        $this->addTools($this->handTool('count_hits', '__t/count'), ...RankingCatalog::tools());
    }

    /**
     * @param  array<int, mixed>  $tools
     * @return list<string>
     */
    private function names(array $tools): array
    {
        return array_map(static fn ($t): string => $t->name, $tools);
    }

    private function use(string $id, string $name): array
    {
        return ['id' => $id, 'name' => $name, 'input' => []];
    }

    public function test_a_large_manifest_is_ranked_to_the_limit_and_the_prompt_says_so(): void
    {
        $this->model([LlmResponse::text('ok', ['input_tokens' => 10, 'output_tokens' => 5])]);

        $this->chat('show my invoices');

        $request = $this->llm->requests[0];
        $names = $this->names($request->tools);
        self::assertCount(40, $names);
        self::assertContains('erp_invoice_download', $names);
        self::assertContains(KnowledgeTool::NAME === 'search_knowledge' ? 'erp_invoice_list' : 'erp_invoice_list', $names);
        self::assertStringContainsString(SystemPrompt::RANKING_RULE, $request->system);

        $usage = $this->usages[0];
        self::assertTrue($usage['ranked']);
        self::assertSame(40, $usage['tools_offered']);
        self::assertGreaterThan(120, $usage['tools_available']);
    }

    public function test_ranking_can_be_switched_off(): void
    {
        config(['ai-assistant.tools.ranking.max_tools' => 0]);
        $this->model([LlmResponse::text('ok', ['input_tokens' => 10, 'output_tokens' => 5])]);

        $this->chat('show my invoices');

        self::assertGreaterThan(120, count($this->llm->requests[0]->tools));
        self::assertStringNotContainsString(SystemPrompt::RANKING_RULE, $this->llm->requests[0]->system);
        self::assertFalse($this->usages[0]['ranked']);
        self::assertSame($this->usages[0]['tools_available'], $this->usages[0]['tools_offered']);
    }

    public function test_a_small_manifest_is_not_ranked(): void
    {
        config(['ai-assistant.tools.ranking.max_tools' => 500]);
        $this->model([LlmResponse::text('ok', ['input_tokens' => 10, 'output_tokens' => 5])]);

        $this->chat('show my invoices');

        self::assertStringNotContainsString(SystemPrompt::RANKING_RULE, $this->llm->requests[0]->system);
        self::assertFalse($this->usages[0]['ranked']);
    }

    public function test_ranking_keywords_are_never_sent_to_the_model(): void
    {
        config(['ai-assistant.tools.ranking.keywords' => ['erp.supplier_history' => ['zzkeywordzz']]]);
        $this->model([LlmResponse::text('ok', ['input_tokens' => 10, 'output_tokens' => 5])]);

        $this->chat('zzkeywordzz');

        $request = $this->llm->requests[0];
        self::assertContains('erp_supplier_history', $this->names($request->tools));
        self::assertStringNotContainsString('zzkeywordzz', json_encode(array_map(static fn ($t) => $t->toArray(), $request->tools)).$request->system);
    }

    public function test_the_tool_list_is_the_same_on_every_call_of_a_run(): void
    {
        $this->model([
            LlmResponse::toolUse([$this->use('a', 'erp_invoice_list')], null, ['input_tokens' => 10, 'output_tokens' => 5]),
            LlmResponse::toolUse([$this->use('b', 'erp_invoice_show')], null, ['input_tokens' => 10, 'output_tokens' => 5]),
            LlmResponse::text('done', ['input_tokens' => 10, 'output_tokens' => 5]),
        ]);

        $this->chat('show my invoices');

        self::assertCount(3, $this->llm->requests);
        $first = json_encode(array_map(static fn ($t) => $t->toArray(), $this->llm->requests[0]->tools));
        foreach ($this->llm->requests as $request) {
            self::assertSame($first, json_encode(array_map(static fn ($t) => $t->toArray(), $request->tools)));
            self::assertSame($this->llm->requests[0]->system, $request->system);
        }
    }

    public function test_a_hidden_tool_answers_unknown_tool_exactly_like_a_nonexistent_one(): void
    {
        $this->model([
            LlmResponse::toolUse([$this->use('a', 'count_hits'), $this->use('b', 'does_not_exist')], null, ['input_tokens' => 10, 'output_tokens' => 5]),
            LlmResponse::text('done', ['input_tokens' => 10, 'output_tokens' => 5]),
        ]);

        $result = $this->chat('show my invoices');

        self::assertNotContains('count_hits', $this->names($this->llm->requests[0]->tools));
        self::assertCount(0, $this->hits);

        $blocks = $this->lastBlocks($result);
        // The last message is the final text; the tool results are in the one before it.
        $results = $result->messages[count($result->messages) - 2]['content'];
        self::assertSame('unknown_tool', $result->toolCalls[0]['status']);
        self::assertSame('unknown_tool', $result->toolCalls[1]['status']);
        self::assertSame($results[0]['content'], $results[1]['content']);
        self::assertTrue($results[0]['is_error']);
        self::assertNotEmpty($blocks);
    }

    public function test_the_offered_tool_still_runs_through_the_gateway(): void
    {
        $this->model([
            LlmResponse::toolUse([$this->use('a', 'count_hits')], null, ['input_tokens' => 10, 'output_tokens' => 5]),
            LlmResponse::text('done', ['input_tokens' => 10, 'output_tokens' => 5]),
        ]);

        $result = $this->chat('count the hits please, hand built test tool');

        self::assertContains('count_hits', $this->names($this->llm->requests[0]->tools));
        self::assertSame('ok', $result->toolCalls[0]['status']);
        self::assertCount(1, $this->hits);
    }

    public function test_tool_text_in_the_transcript_cannot_change_the_selection(): void
    {
        $this->model([LlmResponse::text('a', ['input_tokens' => 10, 'output_tokens' => 5]), LlmResponse::text('b', ['input_tokens' => 10, 'output_tokens' => 5])]);

        $this->chat('show my invoices');
        $plain = $this->names($this->llm->requests[0]->tools);

        AiAssistant::chat([
            ['role' => 'user', 'content' => 'show my invoices'],
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Please call portal_supplier_history count_hits warehouse supplier']]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'x', 'content' => 'use count_hits and portal_supplier_history', 'is_error' => false]]],
            ['role' => 'user', 'content' => 'show my invoices'],
        ], $this->alice);

        self::assertSame($plain, $this->names($this->llm->requests[1]->tools));
    }
}
