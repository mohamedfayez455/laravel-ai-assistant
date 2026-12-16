<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use MohamedFayez\AiAssistant\Chat\ChatResult;
use MohamedFayez\AiAssistant\Chat\Orchestrator;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationManager;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\Exceptions\NoAuthenticatedUser;
use MohamedFayez\AiAssistant\Execution\ExecutionGateway;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Execution\ToolResult;
use MohamedFayez\AiAssistant\Guardrails\UsageManager;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeManager;
use MohamedFayez\AiAssistant\Llm\LlmException;
use MohamedFayez\AiAssistant\Llm\Message;
use MohamedFayez\AiAssistant\Review\ReviewManager;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * The programmatic API behind the AiAssistant facade.
 */
class Assistant
{
    /**
     * Only the container is held: this object may be cached by the facade (and
     * across Octane requests), so nothing request-specific is captured.
     */
    public function __construct(private Container $app) {}

    /**
     * @param  list<Message|array{role: string, content: string|list<array<string, mixed>>}>  $messages
     * @param  Authenticatable|AuthContext|null  $as  null = the current default guard's user
     *
     * @throws NoAuthenticatedUser when there is no user to run as (nothing is sent to the model)
     * @throws \InvalidArgumentException for malformed messages
     * @throws LlmException
     */
    public function chat(array $messages, Authenticatable|AuthContext|null $as = null, ?string $guard = null): ChatResult
    {
        $ctx = $this->context($as, $guard);
        $ctx->user();

        $list = [];
        foreach ($messages as $message) {
            $list[] = $message instanceof Message ? $message : Message::fromArray((array) $message);
        }

        if ($list === [] || end($list)->role !== 'user') {
            throw new \InvalidArgumentException('The last message must be from the user.');
        }

        return $this->app->make(Orchestrator::class)->run($list, $ctx);
    }

    /**
     * The tools this context may be offered.
     *
     * @return list<ToolDefinition>
     */
    public function tools(?AuthContext $ctx = null): array
    {
        return $this->app->make(ToolRegistry::class)->forContext($ctx ?? GuardAuthContext::current());
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function execute(string $tool, array $args = [], ?AuthContext $ctx = null): ToolResult
    {
        return $this->app->make(ExecutionGateway::class)->execute($tool, $args, $ctx ?? GuardAuthContext::current());
    }

    /**
     * The review API (developer overrides, versions, rollback). A fresh instance
     * per call: it holds only collaborators, never request state.
     */
    public function review(): ReviewManager
    {
        return $this->app->make(ReviewManager::class);
    }

    /**
     * The knowledge base: search, index, status, clear. A fresh instance per call.
     */
    public function knowledge(): KnowledgeManager
    {
        return $this->app->make(KnowledgeManager::class);
    }

    /**
     * Proposed writes: propose, find, pending, confirm, cancel. A fresh instance per call (collaborators only).
     * A host that confirms right after proposing, with no human in between, defeats the design.
     */
    public function confirmations(): ConfirmationManager
    {
        return $this->app->make(ConfirmationManager::class);
    }

    /**
     * Token usage per user, tenant and application, with reset (a trusted host API). A fresh instance per call.
     */
    public function usage(): UsageManager
    {
        return $this->app->make(UsageManager::class);
    }

    private function context(Authenticatable|AuthContext|null $as, ?string $guard): AuthContext
    {
        if ($as instanceof AuthContext) {
            return $as;
        }

        if ($as instanceof Authenticatable) {
            return GuardAuthContext::for($as, $guard);
        }

        if ($guard !== null) {
            $user = $this->app->make('auth')->guard($guard)->user();

            if ($user === null) {
                throw new NoAuthenticatedUser('No authenticated user.');
            }

            return GuardAuthContext::for($user, $guard);
        }

        return GuardAuthContext::current();
    }
}
