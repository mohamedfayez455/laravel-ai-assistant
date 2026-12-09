<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Llm\Anthropic;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmException;
use MohamedFayez\AiAssistant\Llm\LlmRequest;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Llm\Message;

/**
 * Anthropic Messages API over Laravel's HTTP client (no SDK).
 *
 * Data egress: this is the only place data leaves the host. Without an API key
 * it refuses BEFORE any HTTP call. The key, request bodies and response bodies
 * are never put in exception messages or logs.
 */
final class AnthropicProvider implements LlmProvider
{
    public const DEFAULT_MODEL = 'claude-sonnet-5-5';

    private const RETRY_STATUSES = [429, 500, 502, 503, 504, 529];

    /**
     * @param  array<string, mixed>  $config  `ai-assistant.llm.anthropic`
     * @param  list<int>  $backoffMs  Sleep before each retry; its length is the number of retries (default: 2).
     */
    public function __construct(private array $config, private array $backoffMs = [500, 1500]) {}

    public function send(LlmRequest $request): LlmResponse
    {
        $key = $this->config['api_key'] ?? null;

        if (! is_string($key) || trim($key) === '') {
            throw LlmException::notConfigured('Anthropic is not configured: set ANTHROPIC_API_KEY.');
        }

        $baseUrl = rtrim((string) ($this->config['base_url'] ?? 'https://api.anthropic.com'), '/');
        $this->assertSecureUrl($baseUrl);

        $started = hrtime(true);
        $budget = $request->remainingSeconds;
        $body = $this->body($request);
        $url = $baseUrl.'/v1/messages';
        $attempts = count($this->backoffMs) + 1;
        $response = null;

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $remaining = $budget === null ? null : $budget - (hrtime(true) - $started) / 1e9;

            if ($remaining !== null && $remaining <= 0) {
                throw new LlmException('The chat time limit was reached before the model answered.');
            }

            try {
                $response = Http::withHeaders([
                    'x-api-key' => trim($key),
                    'anthropic-version' => (string) ($this->config['version'] ?? '2023-06-01'),
                ])->withoutRedirecting()->asJson()->acceptJson()->timeout($this->attemptTimeout($remaining))->post($url, $body);
            } catch (ConnectionException) {
                $response = null;
            }

            $retryAfter = null;
            if ($response !== null) {
                if (! in_array($response->status(), self::RETRY_STATUSES, true)) {
                    break;
                }
                $retryAfter = $this->retryAfter($response);
            }

            if ($attempt === $attempts - 1) {
                break;
            }

            // Back off, but never past the deadline: then give up instead of retrying.
            $delayMs = max($this->backoffMs[$attempt], (int) round(($retryAfter ?? 0) * 1000));
            $left = $budget === null ? null : $budget - (hrtime(true) - $started) / 1e9;

            if ($left !== null && $delayMs / 1000 >= $left) {
                break;
            }

            $this->sleep($delayMs);
        }

        if ($response === null) {
            throw new LlmException('Could not reach the model provider.');
        }

        if (! $response->successful()) {
            throw new LlmException('The model provider returned HTTP '.$response->status().'.');
        }

        return $this->parse($response);
    }

    /**
     * Per-attempt HTTP timeout: the configured one, capped by what is left of the chat budget.
     */
    public function attemptTimeout(?float $remainingSeconds): int
    {
        $configured = max(1, (int) ($this->config['timeout'] ?? 60));

        return $remainingSeconds === null ? $configured : max(1, min($configured, (int) ceil($remainingSeconds)));
    }

    /**
     * The credentials and the conversation travel in this request: only TLS
     * (or loopback, for local proxies and tests) is acceptable.
     */
    private function assertSecureUrl(string $baseUrl): void
    {
        $parts = parse_url($baseUrl);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';

        if ($host === '' || ! ($scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true)))) {
            throw LlmException::notConfigured('Anthropic is not configured: base_url must be an https URL.');
        }
    }

    /**
     * Retry-After in seconds (numeric form only), bounded.
     */
    private function retryAfter(Response $response): ?float
    {
        $value = $response->header('retry-after');

        return is_string($value) && preg_match('/^[0-9]+(\.[0-9]+)?$/D', $value) === 1 ? min((float) $value, 30.0) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(LlmRequest $request): array
    {
        $model = $this->config['model'] ?? null;
        $body = [
            'model' => is_string($model) && $model !== '' ? $model : self::DEFAULT_MODEL,
            'max_tokens' => $request->maxTokens,
            'messages' => array_map(fn (Message $m): array => $this->message($m), $request->messages),
        ];

        if (trim($request->system) !== '') {
            $body['system'] = $request->system;
        }

        if ($request->tools !== []) {
            $body['tools'] = array_map(static function ($tool): array {
                $array = $tool->toArray();

                return ['name' => $array['name'], 'description' => $array['description'], 'input_schema' => $array['input_schema']];
            }, $request->tools);
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function message(Message $message): array
    {
        $blocks = array_map(static function (array $block): array {
            // An empty tool input must be serialized as {} (not []).
            if (($block['type'] ?? null) === 'tool_use' && ($block['input'] ?? []) === []) {
                $block['input'] = new \stdClass;
            }

            return $block;
        }, $message->content);

        return ['role' => $message->role, 'content' => $blocks];
    }

    private function parse(Response $response): LlmResponse
    {
        $data = $response->json();

        if (! is_array($data) || ! is_array($data['content'] ?? null)) {
            throw new LlmException('The model provider returned an unexpected response.');
        }

        $usage = [];
        foreach ((array) ($data['usage'] ?? []) as $key => $value) {
            if (is_string($key) && is_int($value)) {
                $usage[$key] = $value;
            }
        }

        // Content blocks are kept unchanged: they are echoed back on the next turn.
        return new LlmResponse(array_values(array_filter($data['content'], 'is_array')), $this->stopReason($data['stop_reason'] ?? null), $usage);
    }

    /**
     * @param  mixed  $reason
     */
    private function stopReason($reason): string
    {
        switch ($reason) {
            case 'end_turn':
            case 'stop_sequence':
                return LlmResponse::END_TURN;
            case 'tool_use':
                return LlmResponse::TOOL_USE;
            case 'max_tokens':
                return LlmResponse::MAX_TOKENS;
            case 'refusal':
                return LlmResponse::REFUSAL;
            default:
                return LlmResponse::OTHER;
        }
    }

    private function sleep(int $ms): void
    {
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }
}
