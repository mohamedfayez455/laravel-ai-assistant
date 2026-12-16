<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Testing\FakeLlmProvider;
use MohamedFayez\AiAssistant\Tests\ConfirmationTestCase;

/**
 * 1.5 compatibility goldens (ADR 0014 section 10): the provider requests, ChatResult::toArray(), the HTTP chat bodies and the
 * chat_completed audit line of three representative chats (read, knowledge, write proposal) were captured from the 1.5
 * code BEFORE the guardrail plane existed. Below every limit they must stay byte for byte equal.
 *
 * Regenerate only deliberately: REGENERATE_GOLDENS=1 vendor/bin/phpunit --filter ChatCompatibilityGoldensTest
 */
final class ChatCompatibilityGoldensTest extends ConfirmationTestCase
{
    private string $kb;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-03-02 10:00:00');

        $this->kb = sys_get_temp_dir().'/ai-kbgold-'.getmypid().'-'.uniqid('', true);
        is_dir($this->kb) || @mkdir($this->kb, 0755, true) || is_dir($this->kb) || throw new \RuntimeException('mkdir failed');
        exec('cp -R '.escapeshellarg(dirname(__DIR__).'/Fixtures/Knowledge/docs').' '.escapeshellarg($this->kb.'/docs'));
        config([
            'ai-assistant.knowledge.enabled' => true,
            'ai-assistant.knowledge.paths' => [$this->kb.'/docs'],
            'ai-assistant.knowledge.index_path' => $this->kb.'/index',
        ]);
        self::assertSame(0, Artisan::call('ai:knowledge', ['action' => 'index']));
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->kb));

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertGolden(string $name, array $data): void
    {
        $json = (string) preg_replace(
            ['/[0-9a-f]{32,64}/', '/\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(\.\d+)?Z?/', '/"chat_id":\s*"[0-9a-f]{16}"/'],
            ['<hex>', '<time>', '"chat_id":"<chat>"'],
            (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        )."\n";
        $path = dirname(__DIR__).'/Fixtures/Goldens/chat-1.5/'.$name.'.json';

        if (getenv('REGENERATE_GOLDENS') === '1') {
            file_put_contents($path, $json);
        }

        self::assertFileExists($path);
        self::assertSame((string) file_get_contents($path), $json, 'The 1.5 golden "'.$name.'" changed.');
    }

    /**
     * @return array<string, mixed>
     */
    private function requests(FakeLlmProvider $llm): array
    {
        $out = [];
        foreach ($llm->requests as $request) {
            $out[] = [
                'system' => $request->system,
                'max_tokens' => $request->maxTokens,
                'messages' => array_map(static fn ($m): array => $m->toArray(), $request->messages),
                'tools' => array_map(static fn ($t): array => $t->toArray(), $request->tools),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function chatCompletedLine(): array
    {
        $lines = [];
        foreach (explode("\n", $this->auditLog()) as $line) {
            if (preg_match('/ai_assistant\.chat_completed (\{.*\})/', $line, $m) === 1) {
                $lines[] = $m[1];
            }
        }
        self::assertCount(1, $lines);

        return ['message' => 'ai_assistant.chat_completed', 'context' => json_decode($lines[0], true)];
    }

    public function test_golden_read_chat_through_the_php_api(): void
    {
        $llm = $this->model([
            LlmResponse::toolUse([['id' => 'toolu_a', 'name' => 'order_get', 'input' => ['order' => $this->aliceOrder->id]]], 'Let me look.', ['input_tokens' => 1200, 'output_tokens' => 40]),
            LlmResponse::text('Your order is open.', ['input_tokens' => 1500, 'output_tokens' => 20]),
        ]);

        $result = AiAssistant::chat([['role' => 'user', 'content' => 'What is my order?']], $this->alice);

        $this->assertGolden('read', [
            'requests' => $this->requests($llm),
            'result' => $result->toArray(),
            'stop_reason' => $result->stopReason,
            'usage' => $result->usage,
            'transcript' => $result->messages,
            'audit' => $this->chatCompletedLine(),
        ]);
    }

    public function test_with_the_master_switch_off_the_read_chat_is_the_1_5_golden_with_no_usage_line(): void
    {
        // The strictest limits and an unusable store: with the switch off they must not exist.
        config([
            'ai-assistant.guardrails.enabled' => false,
            'ai-assistant.budgets.per_user_daily' => 1,
            'ai-assistant.guardrails.chats_per_minute' => 1,
            'cache.stores.nothing' => ['driver' => 'null'],
            'ai-assistant.guardrails.store' => 'nothing',
        ]);
        $llm = $this->model([
            LlmResponse::toolUse([['id' => 'toolu_a', 'name' => 'order_get', 'input' => ['order' => $this->aliceOrder->id]]], 'Let me look.', ['input_tokens' => 1200, 'output_tokens' => 40]),
            LlmResponse::text('Your order is open.', ['input_tokens' => 1500, 'output_tokens' => 20]),
        ]);

        $result = AiAssistant::chat([['role' => 'user', 'content' => 'What is my order?']], $this->alice);

        $this->assertGolden('read', [
            'requests' => $this->requests($llm),
            'result' => $result->toArray(),
            'stop_reason' => $result->stopReason,
            'usage' => $result->usage,
            'transcript' => $result->messages,
            'audit' => $this->chatCompletedLine(),
        ]);
        self::assertStringNotContainsString('usage_recorded', $this->auditLog());
        self::assertStringNotContainsString('guardrail_tripped', $this->auditLog());
    }

    public function test_golden_read_chat_over_http(): void
    {
        $llm = $this->model([
            LlmResponse::toolUse([['id' => 't1', 'name' => 'order_list', 'input' => []]]),
            LlmResponse::text('You have orders.'),
        ]);

        $response = $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'How many orders?']]]);

        $response->assertOk();
        $this->assertGolden('read_http', [
            'requests' => $this->requests($llm),
            'status' => $response->getStatusCode(),
            'body' => $response->json(),
            'audit' => $this->chatCompletedLine(),
        ]);
    }

    public function test_golden_knowledge_chat(): void
    {
        $llm = $this->model([
            LlmResponse::toolUse([['id' => 'toolu_k', 'name' => 'search_knowledge', 'input' => ['query' => 'refund timelines']]], null, ['input_tokens' => 900, 'output_tokens' => 30]),
            LlmResponse::text('See [K1].', ['input_tokens' => 2000, 'output_tokens' => 25]),
        ]);

        $result = AiAssistant::chat([['role' => 'user', 'content' => 'What is the refund policy?']], $this->alice);

        $this->assertGolden('knowledge', [
            'requests' => $this->requests($llm),
            'result' => $result->toArray(),
            'stop_reason' => $result->stopReason,
            'usage' => $result->usage,
            'transcript' => $result->messages,
            'audit' => $this->chatCompletedLine(),
        ]);
    }

    public function test_golden_write_proposal_over_http(): void
    {
        $llm = $this->model([
            LlmResponse::toolUse([['id' => 'w1', 'name' => 'counter_increment', 'input' => []]]),
            LlmResponse::text('I asked for your confirmation.'),
        ]);

        $response = $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'Please do it.']]]);

        $response->assertOk();
        $this->assertGolden('write_proposal_http', [
            'requests' => $this->requests($llm),
            'status' => $response->getStatusCode(),
            'body' => $response->json(),
            'audit' => $this->chatCompletedLine(),
        ]);
    }
}
