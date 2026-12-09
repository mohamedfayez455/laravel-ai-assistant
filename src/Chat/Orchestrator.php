<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Chat;

use Illuminate\Contracts\Auth\Authenticatable;
use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Execution\Exceptions\NoAuthenticatedUser;
use MohamedFayez\AiAssistant\Execution\ExecutionGateway;
use MohamedFayez\AiAssistant\Execution\ExecutionScope;
use MohamedFayez\AiAssistant\Execution\Redactor;
use MohamedFayez\AiAssistant\Execution\ToolResult;
use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmException;
use MohamedFayez\AiAssistant\Llm\LlmRequest;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Llm\Message;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * The tool loop: ask the model, run the tools it requests (sequentially, each
 * through the ExecutionGateway as the context user), feed the results back,
 * repeat. No streaming. The model can only call tools that are in the manifest
 * for this user's guard, and every call is validated by the gateway.
 */
final class Orchestrator
{
    public const EXHAUSTED_REPLY = 'I could not complete this within the allowed steps.';

    public const LIMIT_REPLY = 'I could not complete this within the allowed limits.';

    public const UNAVAILABLE_REPLY = 'The assistant tools are currently unavailable.';

    public const RECURSION_REPLY = 'The assistant cannot be started from inside a tool call.';

    /** Statuses whose message/body come from the host: never forwarded to the model. */
    private const HOST_STATUSES = ['unauthenticated', 'forbidden', 'not_found', 'rate_limited', 'validation_error'];

    /**
     * @param  array{max_iterations?: int, max_tool_calls?: int, max_duration_seconds?: int|float, system_prompt?: ?string, max_tokens?: int}  $config
     */
    public function __construct(
        private LlmProvider $provider,
        private ToolRegistry $registry,
        private ExecutionGateway $gateway,
        private ExecutionScope $scope,
        private Redactor $redactor,
        private AuditLogger $audit,
        private array $config = [],
    ) {}

    /**
     * @param  list<Message>  $messages  The conversation so far; the last one must be from the user.
     *
     * @throws NoAuthenticatedUser when the context has no user
     * @throws LlmException
     */
    public function run(array $messages, AuthContext $ctx): ChatResult
    {
        $user = $ctx->user();
        $chatId = bin2hex(random_bytes(8));
        $transcript = array_values($messages);
        $usage = [];

        if ($this->scope->isActive()) {
            return $this->finish($chatId, $user, self::RECURSION_REPLY, $transcript, [], 'recursive_execution', $usage, 0);
        }

        try {
            $tools = $this->registry->forContext($ctx);
        } catch (ManifestInvalid) {
            // Nothing is sent to the provider when the manifest cannot be trusted.
            return $this->finish($chatId, $user, self::UNAVAILABLE_REPLY, $transcript, [], 'tools_unavailable', $usage, 0);
        }

        $advertised = [];
        foreach ($tools as $tool) {
            $advertised[$tool->name] = $tool;
        }

        $maxIterations = max(1, (int) ($this->config['max_iterations'] ?? 5));
        $maxToolCalls = max(0, (int) ($this->config['max_tool_calls'] ?? 10));
        $maxDuration = (float) ($this->config['max_duration_seconds'] ?? 60);
        $system = SystemPrompt::build($this->config['system_prompt'] ?? null);
        $gateway = $this->gateway->withChatId($chatId);
        $started = hrtime(true);
        $calls = [];
        $iterations = 0;
        $stop = 'max_iterations';
        $reply = self::EXHAUSTED_REPLY;

        try {
            for ($i = 0; $i < $maxIterations; $i++) {
                // The wall-clock budget also covers model calls, not only tool calls.
                $remaining = $maxDuration - (hrtime(true) - $started) / 1e9;
                if ($remaining <= 0) {
                    $stop = 'time_limit';
                    $reply = self::LIMIT_REPLY;

                    break;
                }

                $iterations++;
                $request = new LlmRequest($system, $transcript, $tools, (int) ($this->config['max_tokens'] ?? 1024), $remaining);
                $response = $this->provider->send($request);
                $usage = $this->addUsage($usage, $response);
                $transcript[] = Message::assistantBlocks($response->content);

                $uses = $response->toolUses();
                if ($response->stopReason !== LlmResponse::TOOL_USE || $uses === []) {
                    $stop = $response->stopReason;
                    $reply = $response->textContent();

                    break;
                }

                $results = [];
                $limit = null;
                foreach ($uses as $use) {
                    if (count($calls) >= $maxToolCalls) {
                        $limit = 'tool_limit';
                    } elseif ((hrtime(true) - $started) / 1e9 > $maxDuration) {
                        $limit = 'time_limit';
                    }

                    $result = $limit !== null
                        ? ToolResult::error('limit_reached', 'Tool call limit reached for this conversation.')
                        : $this->runTool($gateway, $advertised, $use, $ctx);

                    $calls[] = ['name' => $this->label($use['name'] ?? ''), 'status' => $result->status, 'ms' => $result->durationMs];
                    $results[] = Message::toolResultBlock((string) ($use['id'] ?? ''), $this->content($result), ! $result->ok);
                }

                $transcript[] = Message::toolResults($results);

                if ($limit !== null) {
                    $stop = $limit;
                    $reply = self::LIMIT_REPLY;

                    break;
                }
            }
        } catch (\Throwable $e) {
            // The audit record is written even when the provider fails.
            $this->audit->chatCompleted($this->auditRecord($chatId, $user, $iterations, count($calls), 'error', $usage));

            throw $e;
        }

        // A transcript must never end with tool_use blocks nobody answered.
        $transcript = $this->dropUnansweredToolUses($transcript);

        return $this->finish($chatId, $user, $reply, $transcript, $calls, $stop, $usage, $iterations);
    }

    /**
     * @param  array<string, ToolDefinition>  $advertised
     * @param  array<string, mixed>  $use
     */
    private function runTool(ExecutionGateway $gateway, array $advertised, array $use, AuthContext $ctx): ToolResult
    {
        $name = $use['name'] ?? null;

        // Only tools advertised to this user are callable; anything else never reaches the gateway.
        if (! is_string($name) || ! isset($advertised[$name])) {
            return ToolResult::error('unknown_tool', 'Unknown tool.');
        }

        $input = $use['input'] ?? [];

        return $gateway->execute($name, is_array($input) ? $input : ['__invalid' => true], $ctx);
    }

    /**
     * What the model sees for a result. Errors carry the typed status; messages
     * and bodies that came from the host are never forwarded.
     */
    private function content(ToolResult $result): string
    {
        $array = $result->toArray();

        if (! $result->ok) {
            if (in_array($result->status, self::HOST_STATUSES, true)) {
                unset($array['message']);
            }
            // Validation errors help the model fix its arguments; they are redacted below.
            if ($result->status !== 'validation_error') {
                unset($array['errors']);
            }
        }

        return (string) json_encode($this->redactor->redact($array), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * @param  array<string, int>  $usage
     * @return array<string, mixed>
     */
    private function auditRecord(string $chatId, Authenticatable $user, int $iterations, int $toolCalls, string $stop, array $usage): array
    {
        return [
            'chat_id' => $chatId,
            'user_id' => $user->getAuthIdentifier(),
            'iterations' => $iterations,
            'tool_calls' => $toolCalls,
            'stop_reason' => $stop,
            'usage' => $usage,
        ];
    }

    /**
     * Strip tool_use blocks from a trailing assistant message (a stop such as
     * max_tokens leaves them unanswered); drop the message if nothing is left.
     *
     * @param  list<Message>  $transcript
     * @return list<Message>
     */
    private function dropUnansweredToolUses(array $transcript): array
    {
        $last = end($transcript);

        if (! $last instanceof Message || $last->role !== 'assistant') {
            return $transcript;
        }

        $kept = array_values(array_filter($last->content, static fn ($b): bool => ! is_array($b) || ($b['type'] ?? null) !== 'tool_use'));

        if (count($kept) === count($last->content)) {
            return $transcript;
        }

        array_pop($transcript);
        if ($kept !== []) {
            $transcript[] = Message::assistantBlocks($kept);
        }

        return $transcript;
    }

    /**
     * @param  array<string, int>  $usage
     * @return array<string, int>
     */
    private function addUsage(array $usage, LlmResponse $response): array
    {
        foreach ($response->usage as $key => $value) {
            $usage[$key] = ($usage[$key] ?? 0) + $value;
        }

        return $usage;
    }

    /**
     * @param  mixed  $name
     */
    private function label($name): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_-]/', '?', is_string($name) ? $name : ''), 0, 64);
    }

    /**
     * @param  list<Message>  $transcript
     * @param  list<array{name: string, status: string, ms: int}>  $calls
     * @param  array<string, int>  $usage
     */
    private function finish(string $chatId, Authenticatable $user, string $reply, array $transcript, array $calls, string $stop, array $usage, int $iterations): ChatResult
    {
        $this->audit->chatCompleted($this->auditRecord($chatId, $user, $iterations, count($calls), $stop, $usage));

        return new ChatResult(
            $reply,
            array_map(static fn (Message $m): array => $m->toArray(), $transcript),
            $calls,
            $stop,
            $usage,
            $chatId,
        );
    }
}
