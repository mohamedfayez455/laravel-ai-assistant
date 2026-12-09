<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use MohamedFayez\AiAssistant\Llm\Anthropic\AnthropicProvider;
use MohamedFayez\AiAssistant\Llm\LlmException;
use MohamedFayez\AiAssistant\Llm\LlmRequest;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Llm\Message;
use MohamedFayez\AiAssistant\Tests\TestCase;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;

final class AnthropicProviderTest extends TestCase
{
    private const KEY = 'sk-ant-test-SECRETKEY';

    /**
     * @param  array<string, mixed>  $config
     */
    private function provider(array $config = []): AnthropicProvider
    {
        return new AnthropicProvider($config + [
            'api_key' => self::KEY, 'model' => 'claude-sonnet-5-5', 'base_url' => 'https://api.anthropic.com',
            'version' => '2023-06-01', 'max_tokens' => 1024, 'timeout' => 30,
        ], [0, 0]);
    }

    private function tool(string $name, bool $withParam): ToolDefinition
    {
        return new ToolDefinition($name, 'order.show', 'Show an order.', [
            'type' => 'object',
            'properties' => $withParam ? ['order' => ['type' => 'integer']] : [],
            'required' => $withParam ? ['order'] : [],
            'additionalProperties' => false,
        ], ['method' => 'GET', 'uri' => 'orders/{order}', 'route_name' => null, 'action' => 'A@b', 'path_params' => [], 'query_params' => [], 'auth_guards' => []]);
    }

    private function request(): LlmRequest
    {
        return new LlmRequest('Be brief.', [
            Message::user('hello'),
            Message::assistantBlocks([['type' => 'text', 'text' => 'ok'], ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'ping', 'input' => []]]),
            Message::toolResults([Message::toolResultBlock('toolu_1', '{"ok":true}', false)]),
        ], [$this->tool('order_show', true), $this->tool('ping', false)], 512);
    }

    private function ok(array $overrides = []): array
    {
        return $overrides + ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Hi']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]];
    }

    public function test_request_shape_and_headers(): void
    {
        Http::fake(['*' => Http::response($this->ok())]);

        $this->provider()->send($this->request());

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r): bool {
            $body = json_decode($r->body(), true);

            self::assertSame('POST', $r->method());
            self::assertSame('https://api.anthropic.com/v1/messages', $r->url());
            self::assertSame([self::KEY], $r->header('x-api-key'));
            self::assertSame(['2023-06-01'], $r->header('anthropic-version'));
            self::assertStringContainsString('application/json', $r->header('Content-Type')[0]);
            self::assertSame('claude-sonnet-5-5', $body['model']);
            self::assertSame(512, $body['max_tokens']);
            self::assertSame('Be brief.', $body['system']);
            self::assertSame(['model', 'max_tokens', 'messages', 'system', 'tools'], array_keys($body));
            self::assertSame('user', $body['messages'][0]['role']);
            self::assertSame([['type' => 'text', 'text' => 'hello']], $body['messages'][0]['content']);
            self::assertSame('toolu_1', $body['messages'][1]['content'][1]['id']);
            self::assertSame([['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => '{"ok":true}', 'is_error' => false]], $body['messages'][2]['content']);
            self::assertSame(['name', 'description', 'input_schema'], array_keys($body['tools'][0]));
            self::assertSame('order_show', $body['tools'][0]['name']);
            self::assertSame('integer', $body['tools'][0]['input_schema']['properties']['order']['type']);
            // Empty objects are objects, not lists.
            self::assertStringContainsString('"input":{}', $r->body());
            self::assertStringContainsString('"properties":{}', $r->body());

            return true;
        });
    }

    public function test_optional_parts_are_omitted_and_the_model_has_a_default(): void
    {
        Http::fake(['*' => Http::response($this->ok())]);

        $this->provider(['model' => ''])->send(new LlmRequest('  ', [Message::user('x')], [], 100));

        Http::assertSent(function (Request $r): bool {
            $body = json_decode($r->body(), true);

            return $body['model'] === 'claude-sonnet-5-5' && ! isset($body['system']) && ! isset($body['tools']);
        });
    }

    public function test_base_url_version_and_model_come_from_config(): void
    {
        Http::fake(['*' => Http::response($this->ok())]);

        $this->provider(['base_url' => 'https://proxy.example.com/', 'version' => '2024-01-01', 'model' => 'claude-x'])->send($this->request());

        Http::assertSent(fn (Request $r) => $r->url() === 'https://proxy.example.com/v1/messages'
            && $r->header('anthropic-version') === ['2024-01-01']
            && json_decode($r->body(), true)['model'] === 'claude-x');
    }

    public function test_it_parses_text_tool_use_and_usage(): void
    {
        $blocks = [['type' => 'text', 'text' => 'Looking'], ['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'order_show', 'input' => ['order' => 5]], ['type' => 'thinking', 'thinking' => 'x', 'signature' => 's']];
        Http::fake(['*' => Http::response($this->ok(['content' => $blocks, 'stop_reason' => 'tool_use']))]);

        $response = $this->provider()->send($this->request());

        self::assertSame('tool_use', $response->stopReason);
        self::assertSame($blocks, $response->content, 'blocks are kept unchanged for echoing');
        self::assertSame('Looking', $response->textContent());
        self::assertSame('order_show', $response->toolUses()[0]['name']);
        self::assertSame(['input_tokens' => 10, 'output_tokens' => 5], $response->usage);
    }

    public function test_stop_reasons_are_mapped(): void
    {
        $map = ['end_turn' => 'end_turn', 'stop_sequence' => 'end_turn', 'tool_use' => 'tool_use', 'max_tokens' => 'max_tokens', 'refusal' => 'refusal', 'pause_turn' => 'other', 'weird' => 'other', null => 'other'];

        $current = null;
        Http::fake(['*' => function () use (&$current) {
            return Http::response($this->ok(['stop_reason' => $current]));
        }]);

        foreach ($map as $in => $out) {
            $current = $in;
            self::assertSame($out, $this->provider()->send($this->request())->stopReason, (string) $in);
        }
    }

    public function test_it_retries_on_529_then_succeeds(): void
    {
        Http::fake(['*' => Http::sequence()->push(['type' => 'error'], 529)->push(['type' => 'error'], 429)->push($this->ok())]);

        $response = $this->provider()->send($this->request());

        self::assertSame('Hi', $response->textContent());
        Http::assertSentCount(3);
    }

    public function test_retries_are_bounded_and_failure_leaks_nothing(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'overloaded; key '.self::KEY.' body: hello']], 529)]);

        try {
            $this->provider()->send($this->request());
            self::fail('Expected LlmException');
        } catch (LlmException $e) {
            self::assertSame('The model provider returned HTTP 529.', $e->getMessage());
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
            self::assertStringNotContainsString('hello', $e->getMessage());
            self::assertFalse($e->isNotConfigured());
        }

        Http::assertSentCount(3);
    }

    public function test_other_statuses_are_not_retried_and_map_to_an_exception_without_secrets(): void
    {
        $current = 0;
        Http::fake(['*' => function () use (&$current) {
            return Http::response(['error' => ['message' => 'invalid x-api-key '.self::KEY]], $current);
        }]);

        foreach ([400, 401, 403, 404] as $status) {
            $current = $status;

            try {
                $this->provider()->send($this->request());
                self::fail('Expected LlmException');
            } catch (LlmException $e) {
                self::assertSame('The model provider returned HTTP '.$status.'.', $e->getMessage());
                self::assertStringNotContainsString(self::KEY, $e->getMessage().$e->getTraceAsString());
            }

        }

        Http::assertSentCount(4);
    }

    public function test_connection_failures_are_retried_and_reported_without_details(): void
    {
        Http::fake(['*' => static function (): void {
            throw new ConnectionException('cURL error 6: could not resolve host api.anthropic.com for key '.self::KEY);
        }]);

        try {
            $this->provider()->send($this->request());
            self::fail('Expected LlmException');
        } catch (LlmException $e) {
            self::assertSame('Could not reach the model provider.', $e->getMessage());
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function test_malformed_responses_are_rejected(): void
    {
        foreach ([['nope' => 1], ['content' => 'text'], 'not json'] as $body) {
            Http::fake(['*' => Http::response($body, 200)]);

            try {
                $this->provider()->send($this->request());
                self::fail('Expected LlmException');
            } catch (LlmException $e) {
                self::assertStringNotContainsString('nope', $e->getMessage());
            }
        }
    }

    public function test_without_an_api_key_it_refuses_and_sends_nothing(): void
    {
        Http::fake();

        foreach ([null, '', '   ', 123, []] as $key) {
            try {
                $this->provider(['api_key' => $key])->send($this->request());
                self::fail('Expected LlmException');
            } catch (LlmException $e) {
                self::assertTrue($e->isNotConfigured());
                self::assertStringContainsString('not configured', $e->getMessage());
            }
        }

        $provider = new AnthropicProvider([]);
        try {
            $provider->send($this->request());
            self::fail('Expected LlmException');
        } catch (LlmException $e) {
            self::assertTrue($e->isNotConfigured());
        }

        Http::assertNothingSent();
    }

    public function test_the_response_type_is_an_llm_response(): void
    {
        Http::fake(['*' => Http::response($this->ok())]);

        self::assertInstanceOf(LlmResponse::class, $this->provider()->send($this->request()));
    }

    public function test_base_url_must_be_https_unless_it_is_loopback(): void
    {
        Http::fake(['*' => Http::response($this->ok())]);

        foreach (['http://api.anthropic.com', 'http://proxy.example.com', 'ftp://api.anthropic.com', 'api.anthropic.com', '', 'http://localhost.evil.com', 'https://', 'javascript:alert(1)'] as $url) {
            try {
                $this->provider(['base_url' => $url])->send($this->request());
                self::fail('Expected refusal of '.$url);
            } catch (LlmException $e) {
                self::assertTrue($e->isNotConfigured(), $url);
                self::assertStringContainsString('https', $e->getMessage());
            }
        }

        Http::assertNothingSent();

        foreach (['https://api.anthropic.com', 'http://localhost:8080', 'http://127.0.0.1:9000/', 'https://proxy.example.com/base'] as $url) {
            self::assertSame('Hi', $this->provider(['base_url' => $url])->send($this->request())->textContent(), $url);
        }
    }

    public function test_redirects_are_not_followed(): void
    {
        $options = null;
        Http::fake(['*' => function ($request, $opts = []) use (&$options) {
            $options = $opts;

            return Http::response('', 302, ['Location' => 'https://evil.example/steal']);
        }]);

        try {
            $this->provider()->send($this->request());
            self::fail('Expected LlmException');
        } catch (LlmException $e) {
            self::assertSame('The model provider returned HTTP 302.', $e->getMessage());
        }

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.example'));
        if ($options !== []) {
            self::assertFalse($options['allow_redirects']);
        }
    }

    public function test_the_attempt_timeout_never_exceeds_the_remaining_budget(): void
    {
        $provider = $this->provider(['timeout' => 30]);

        self::assertSame(30, $provider->attemptTimeout(null));
        self::assertSame(30, $provider->attemptTimeout(100.0));
        self::assertSame(6, $provider->attemptTimeout(5.2));
        self::assertSame(1, $provider->attemptTimeout(0.2));
        self::assertSame(1, $provider->attemptTimeout(-5.0));
    }

    public function test_an_exhausted_budget_sends_nothing(): void
    {
        Http::fake(['*' => Http::response($this->ok())]);
        $request = $this->request();
        $request->remainingSeconds = 0.0;

        $this->expectException(LlmException::class);
        try {
            $this->provider()->send($request);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_retry_after_longer_than_the_budget_gives_up_instead_of_waiting(): void
    {
        Http::fake(['*' => Http::response(['type' => 'error'], 429, ['Retry-After' => '20'])]);
        $request = $this->request();
        $request->remainingSeconds = 2.0;
        $started = microtime(true);

        try {
            $this->provider()->send($request);
            self::fail('Expected LlmException');
        } catch (LlmException $e) {
            self::assertSame('The model provider returned HTTP 429.', $e->getMessage());
        }

        self::assertLessThan(1.0, microtime(true) - $started, 'must not sleep past the deadline');
        Http::assertSentCount(1);
    }

    public function test_retry_after_is_honoured_when_it_fits_and_ignored_when_malformed(): void
    {
        Http::fake(['*' => Http::sequence()->push(['type' => 'error'], 429, ['Retry-After' => '0'])->push(['type' => 'error'], 529, ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'])->push($this->ok())]);
        $request = $this->request();
        $request->remainingSeconds = 5.0;

        self::assertSame('Hi', $this->provider()->send($request)->textContent());
        Http::assertSentCount(3);
    }

    public function test_retry_after_larger_than_the_backoff_is_waited_for(): void
    {
        Http::fake(['*' => Http::sequence()->push(['type' => 'error'], 429, ['Retry-After' => '1'])->push($this->ok())]);
        $request = $this->request();
        $request->remainingSeconds = 5.0;
        $started = microtime(true);
        $this->provider()->send($request);
        self::assertGreaterThanOrEqual(0.9, microtime(true) - $started);
    }
}
