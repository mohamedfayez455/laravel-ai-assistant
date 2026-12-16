<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Chat;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Execution\Exceptions\NoAuthenticatedUser;
use MohamedFayez\AiAssistant\Execution\ExecutionGateway;
use MohamedFayez\AiAssistant\Execution\ExecutionScope;
use MohamedFayez\AiAssistant\Execution\Redactor;
use MohamedFayez\AiAssistant\Execution\ToolResult;
use MohamedFayez\AiAssistant\Guardrails\ChatGuard;
use MohamedFayez\AiAssistant\Guardrails\Guardrails;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeTool;
use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmException;
use MohamedFayez\AiAssistant\Llm\LlmRequest;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Llm\Message;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolRanker;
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

    public const BUDGET_REPLY = 'The assistant\'s daily usage limit has been reached. Please try again later.';

    public const RECURSION_REPLY = 'The assistant cannot be started from inside a tool call.';

    public const PENDING = 'pending_confirmation';

    public const PENDING_MESSAGE = 'Not done yet. The user must confirm this exact change in the application. Do not say it was done.';

    public const PENDING_DESTRUCTIVE_MESSAGE = 'Not done yet. The user must confirm this deletion in the application with their password. Do not say it was deleted.';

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
        private ?KnowledgeTool $knowledge = null,
        private ?\Closure $confirmations = null,
        private ?Guardrails $guardrails = null,
        // ADR 0014 section 8: null = every tool is offered, as in 1.5.
        private ?ToolRanker $ranker = null,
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

        // Store usability, tenant, chats per minute and an already exhausted scope are decided before anything is sent.
        $guard = $this->guardrails?->start($ctx, $chatId);
        $refusal = $guard?->refusal();
        if ($refusal !== null) {
            return $this->finish($chatId, $user, $this->replyFor($refusal['stop']), $transcript, [], $refusal['stop'], $usage, 0, [], [], $refusal['guardrail']);
        }

        // Destructive tools (ADR 0015 §3): only those the user's own words match, with or without ranking. A no-op without one.
        $tools = ($this->ranker ?? new ToolRanker)->matching($tools, $transcript);

        $advertised = [];
        foreach ($tools as $tool) {
            $advertised[$tool->name] = $tool;
        }

        // The built-in knowledge tool: only when available for this context, and never over a manifest tool of that name.
        $knowledge = $this->knowledge !== null && $this->knowledge->availableFor($ctx);
        if ($knowledge && isset($advertised[KnowledgeTool::NAME])) {
            $knowledge = false;
            $this->warnCollision();
        }
        if ($knowledge) {
            $tools[] = $this->knowledge->spec();
        }

        // Large tool sets: one selection per run, so the tool list is identical on every call. Never grants access:
        // a tool that was not offered is not in $advertised and answers unknown_tool like a nonexistent name.
        $available = count($tools);
        $ranked = false;
        if ($this->ranker !== null) {
            $ranking = $this->ranker->rank($tools, $transcript);
            $tools = $ranking->tools;
            $ranked = $ranking->ranked;
            $advertised = [];
            foreach ($tools as $tool) {
                if ($tool instanceof ToolDefinition) {
                    $advertised[$tool->name] = $tool;
                }
            }
        }

        $maxIterations = max(1, (int) ($this->config['max_iterations'] ?? 5));
        $maxToolCalls = max(0, (int) ($this->config['max_tool_calls'] ?? 10));
        $maxDuration = (float) ($this->config['max_duration_seconds'] ?? 60);
        $writes = false;
        $destructive = false;
        foreach ($advertised as $tool) {
            $writes = $writes || $tool->isWrite();
            $destructive = $destructive || $tool->isDestructive();
        }
        $system = SystemPrompt::build($this->config['system_prompt'] ?? null, $knowledge, $writes, $ranked, $destructive);
        $gateway = $this->gateway->withChatId($chatId);
        $started = hrtime(true);
        $calls = [];
        $sources = [];
        $pending = [];
        $refCount = 0;
        $iterations = 0;
        $stop = 'max_iterations';
        $reply = self::EXHAUSTED_REPLY;
        $guardrail = null;

        // While this loop runs, no confirmation can be given in this process (the model must never confirm).
        $this->scope->enterChat();

        try {
            for ($i = 0; $i < $maxIterations; $i++) {
                // The wall-clock budget also covers model calls, not only tool calls.
                $remaining = $maxDuration - (hrtime(true) - $started) / 1e9;
                if ($remaining <= 0) {
                    $stop = 'time_limit';
                    $reply = self::LIMIT_REPLY;

                    break;
                }

                $request = new LlmRequest($system, $transcript, $tools, (int) ($this->config['max_tokens'] ?? 1024), $remaining);

                // Reserve the worst case of this call on every budget scope; a refusal means it is not sent.
                $refusal = $guard?->beforeCall($request);
                if ($refusal !== null) {
                    $stop = $refusal['stop'];
                    $reply = $this->replyFor($stop);
                    $guardrail = $refusal['guardrail'];

                    break;
                }

                $iterations++;

                try {
                    $response = $this->provider->send($request);
                } catch (\Throwable $e) {
                    // Nothing was billed for a failed call: give the reservation back.
                    $guard?->afterError();

                    throw $e;
                }

                $guard?->afterCall($response);
                $usage = $this->addUsage($usage, $response);
                $transcript[] = Message::assistantBlocks($response->content);

                $uses = $response->toolUses();
                if ($response->stopReason !== LlmResponse::TOOL_USE || $uses === []) {
                    $stop = $response->stopReason;
                    $reply = $response->textContent();

                    break;
                }

                // No tool runs when the next model call could not be afforded: its result could never be read.
                $refusal = $guard?->canContinue(new LlmRequest($system, $transcript, $tools, (int) ($this->config['max_tokens'] ?? 1024)));
                if ($refusal !== null) {
                    $status = $refusal['stop'] === 'budget_exceeded' ? 'budget_exceeded' : 'guardrails_unavailable';
                    $results = [];
                    foreach ($uses as $use) {
                        $calls[] = ['name' => $this->label($use['name'] ?? ''), 'status' => $status, 'ms' => 0];
                        $results[] = Message::toolResultBlock((string) ($use['id'] ?? ''), $this->content(ToolResult::error($status, ChatGuard::TOOL_MESSAGES[$status])), true);
                    }
                    $transcript[] = Message::toolResults($results);
                    $stop = $refusal['stop'];
                    $reply = $this->replyFor($stop);
                    $guardrail = $refusal['guardrail'];

                    break;
                }

                $results = [];
                $limit = null;
                $guardStop = null;
                foreach ($uses as $use) {
                    if (count($calls) >= $maxToolCalls) {
                        $limit = 'tool_limit';
                    } elseif ((hrtime(true) - $started) / 1e9 > $maxDuration) {
                        $limit = 'time_limit';
                    }

                    $name = $use['name'] ?? null;
                    $known = is_string($name) && (isset($advertised[$name]) || ($knowledge && $name === KnowledgeTool::NAME));

                    if ($limit !== null || $guardStop !== null) {
                        $result = ToolResult::error('limit_reached', 'Tool call limit reached for this conversation.');
                    } else {
                        $refused = null;
                        if ($guard !== null && $known) {
                            $input = $use['input'] ?? [];
                            $refused = $guard->beforeTool($name, is_array($input) ? $input : ['__invalid' => true], $this->label($name));
                        }

                        if ($refused !== null) {
                            // A refused call is never dispatched; it is still a call the model made.
                            $result = ToolResult::error($refused['status'], $refused['message']);
                            if ($refused['stop'] !== null) {
                                $guardStop = $refused;
                            }
                        } else {
                            $result = $knowledge && $name === KnowledgeTool::NAME
                                ? $this->runKnowledge($use, $ctx, $chatId, $refCount, $sources)
                                : $this->runTool($gateway, $advertised, $use, $ctx, $chatId, $pending);

                            if ($guard !== null && $known) {
                                $guard->afterTool($name, $result);
                            }
                        }
                    }

                    $calls[] = ['name' => $this->label($use['name'] ?? ''), 'status' => $result->status, 'ms' => $result->durationMs];
                    // A proposed write is not an error: the model must not retry it.
                    $results[] = Message::toolResultBlock((string) ($use['id'] ?? ''), $this->content($result), ! $result->ok && $result->status !== self::PENDING);
                }

                $transcript[] = Message::toolResults($results);

                if ($limit !== null) {
                    $stop = $limit;
                    $reply = self::LIMIT_REPLY;

                    break;
                }

                if ($guardStop !== null) {
                    $stop = $guardStop['stop'];
                    $reply = $this->replyFor($stop);
                    $guardrail = $guardStop['guardrail'];

                    break;
                }
            }
        } catch (\Throwable $e) {
            // The audit record is written even when the provider fails.
            $guard?->recordUsage($available, count($tools), $ranked);
            $this->audit->chatCompleted($this->auditRecord($chatId, $user, $iterations, count($calls), 'error', $usage));

            throw $e;
        } finally {
            $this->scope->leaveChat();
        }

        // A transcript must never end with tool_use blocks nobody answered.
        $transcript = $this->dropUnansweredToolUses($transcript);

        $guard?->recordUsage($available, count($tools), $ranked);

        return $this->finish($chatId, $user, $reply, $transcript, $calls, $stop, $usage, $iterations, array_values($sources), $pending, $guardrail);
    }

    private function replyFor(string $stop): string
    {
        return match ($stop) {
            'budget_exceeded' => self::BUDGET_REPLY,
            'rate_limited', 'loop_detected' => self::LIMIT_REPLY,
            default => self::UNAVAILABLE_REPLY,
        };
    }

    /**
     * @param  array<string, ToolDefinition>  $advertised
     * @param  array<string, mixed>  $use
     * @param  list<array<string, mixed>>  $pending  Collects the public shape of every proposed write.
     */
    private function runTool(ExecutionGateway $gateway, array $advertised, array $use, AuthContext $ctx, string $chatId, array &$pending): ToolResult
    {
        $name = $use['name'] ?? null;

        // Only tools advertised to this user are callable; anything else never reaches the gateway.
        if (! is_string($name) || ! isset($advertised[$name])) {
            return ToolResult::error('unknown_tool', 'Unknown tool.');
        }

        $input = $use['input'] ?? [];
        $input = is_array($input) ? $input : ['__invalid' => true];

        // A write tool only PROPOSES: this class has no code path that dispatches one.
        if ($advertised[$name]->isWrite()) {
            return $this->propose($name, $input, $ctx, $chatId, $pending);
        }

        return $gateway->execute($name, $input, $ctx);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $pending
     */
    private function propose(string $name, array $input, AuthContext $ctx, string $chatId, array &$pending): ToolResult
    {
        $started = hrtime(true);

        try {
            if ($this->confirmations === null) {
                throw new ConfirmationRefused(ConfirmationRefused::WRITES_DISABLED);
            }

            $manager = ($this->confirmations)();
            $confirmation = $manager->propose($name, $input, $ctx, $chatId);
            $waiting = count($manager->pending($ctx));
        } catch (ConfirmationRefused $e) {
            return ToolResult::error($e->status, $e->getMessage());
        } catch (\Throwable) {
            return ToolResult::error('server_error', 'The change could not be proposed.');
        }

        // The same proposal twice in one chat is returned once.
        $public = $confirmation->toPublicArray($manager->passwordConfirmed($confirmation, $ctx));
        if (! in_array($confirmation->id, array_column($pending, 'id'), true)) {
            $pending[] = $public;
        }

        // The model gets the package-built summary and NO id: it cannot use it and it must not leave the server.
        $result = new ToolResult(false, self::PENDING, 0, null, false, $confirmation->isDestructive() ? self::PENDING_DESTRUCTIVE_MESSAGE : self::PENDING_MESSAGE, (int) round((hrtime(true) - $started) / 1_000_000));
        $result->meta['summary'] = $confirmation->summary;
        // How many changes of this user already wait: the model and the UI can tell the user instead of piling up more.
        $result->meta['pending_count'] = $waiting;

        return $result;
    }

    /**
     * The built-in search_knowledge tool, handled in-process (never through the gateway). Cited
     * excerpts are collected, de-duplicated by chunk, for ChatResult::$sources.
     *
     * @param  array<string, mixed>  $use
     * @param  array<string, array{ref: string, source: string, title: string, heading: string}>  $sources
     */
    private function runKnowledge(array $use, AuthContext $ctx, string $chatId, int &$refCount, array &$sources): ToolResult
    {
        $input = $use['input'] ?? [];
        $result = $this->knowledge->handle(is_array($input) ? $input : ['__invalid' => true], $ctx, $chatId, $refCount);

        $refCount += (int) ($result->meta['excerpts'] ?? 0);
        foreach ((array) ($result->meta['sources'] ?? []) as $source) {
            if (! isset($sources[$source['chunk_id']])) {
                $sources[$source['chunk_id']] = ['ref' => $source['ref'], 'source' => $source['source'], 'title' => $source['title'], 'heading' => $source['heading']];
            }
        }

        return $result;
    }

    private function warnCollision(): void
    {
        try {
            Log::warning('ai_assistant.knowledge: the manifest already publishes a tool named "'.KnowledgeTool::NAME.'"; the built-in knowledge tool is not advertised.');
        } catch (\Throwable) {
            // Logging must not break a chat.
        }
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

        if ($result->status === self::PENDING) {
            $array['summary'] = (string) ($result->meta['summary'] ?? '');
            $array['pending_count'] = (int) ($result->meta['pending_count'] ?? 0);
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
     * @param  list<array{ref: string, source: string, title: string, heading: string}>  $sources
     * @param  list<array<string, mixed>>  $pending
     * @param  array<string, mixed>|null  $guardrail
     */
    private function finish(string $chatId, Authenticatable $user, string $reply, array $transcript, array $calls, string $stop, array $usage, int $iterations, array $sources = [], array $pending = [], ?array $guardrail = null): ChatResult
    {
        $this->audit->chatCompleted($this->auditRecord($chatId, $user, $iterations, count($calls), $stop, $usage));

        return new ChatResult(
            $reply,
            array_map(static fn (Message $m): array => $m->toArray(), $transcript),
            $calls,
            $stop,
            $usage,
            $chatId,
            $sources,
            $pending,
            $guardrail,
        );
    }
}
