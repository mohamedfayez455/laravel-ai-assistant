<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\ExecutionStrategy;
use MohamedFayez\AiAssistant\Execution\Exceptions\InvalidArguments;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Execution\Exceptions\NoAuthenticatedUser;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * The single entry point for running a tool:
 * kill switch -> recursion guard -> tool lookup -> identity -> argument
 * validation -> strategy -> audit. EVERY failure is a ToolResult, never an
 * exception to the model loop.
 */
final class ExecutionGateway
{
    private ?string $chatId = null;

    /**
     * @param  list<ExecutionStrategy>  $strategies
     */
    public function __construct(
        private ToolRegistry $registry,
        private ArgumentValidator $validator,
        private array $strategies,
        private ExecutionScope $scope,
        private AuditLogger $audit,
        private bool $enabled = true,
        private string $claimSecret = '',
        private ?\Closure $allowWrites = null,
        private ?\Closure $allowDestructive = null,
    ) {}

    /**
     * Whether tool execution is switched on (`execution.enabled`).
     */
    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function withChatId(?string $chatId): self
    {
        $copy = clone $this;
        $copy->chatId = $chatId;

        return $copy;
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function execute(string $toolName, array $args, AuthContext $ctx): ToolResult
    {
        $started = hrtime(true);
        $tool = null;
        $manifestHash = null;

        try {
            $result = $this->run($toolName, $args, $ctx, $tool, $manifestHash);
        } catch (\Throwable) {
            $result = ToolResult::error('server_error', 'The tool failed.');
        }

        $result = $result->with((int) round((hrtime(true) - $started) / 1_000_000));

        $this->record($toolName, $tool, $manifestHash, $ctx, $result);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  ToolDefinition|null  $tool
     */
    private function run(string $toolName, array $args, AuthContext $ctx, &$tool, ?string &$manifestHash): ToolResult
    {
        if (! $this->enabled) {
            return ToolResult::error('disabled', 'Tool execution is disabled.');
        }

        if ($this->scope->isActive()) {
            return ToolResult::error('recursive_execution', 'Tools cannot be run from inside a tool call.');
        }

        try {
            $manifest = $this->registry->manifest();
            $manifestHash = $manifest->manifestHash;
            $tool = $this->registry->find($toolName);
        } catch (ManifestInvalid) {
            return ToolResult::error('manifest_invalid', 'The tool manifest is missing or invalid.');
        }

        if ($tool === null) {
            return ToolResult::error('unknown_tool', 'Unknown tool.');
        }

        // Writes run only through ConfirmationManager::confirm(): nothing here ever dispatches one.
        if ($tool->isWrite()) {
            return ToolResult::error('confirmation_required', 'This tool changes data and can only run after the user confirms it.');
        }

        try {
            $ctx->user();
        } catch (NoAuthenticatedUser) {
            return ToolResult::error('unauthenticated', 'No authenticated user.');
        }

        try {
            $clean = $this->validator->validate($tool->inputSchema, $args, $tool->binding['path_params']);
        } catch (InvalidArguments $e) {
            return ToolResult::error('invalid_arguments', $e->getMessage());
        }

        foreach ($this->strategies as $strategy) {
            if (! $strategy->supports($tool)) {
                continue;
            }

            $this->scope->enter();

            try {
                return $strategy->execute($tool, $clean, $ctx);
            } finally {
                $this->scope->leave();
            }
        }

        return ToolResult::error('server_error', 'No execution strategy supports this tool.');
    }

    /**
     * Dispatches ONE confirmed write. Only ConfirmationManager::confirm() can call it successfully: it needs the
     * ClaimedWrite capability it issues after it claimed the confirmation. Besides that: allow_writes on, a write
     * tool, kill switch -> recursion guard -> scope -> strategy; every failure is a ToolResult carrying
     * `performed`. No `tool_executed` line (writes have their own audit records).
     */
    public function executeWrite(ClaimedWrite $claim, AuthContext $ctx): ToolResult
    {
        $started = hrtime(true);

        try {
            if (! $claim->verifiedBy($this->claimSecret) || ! $claim->tool()->isWrite()) {
                $result = ToolResult::error('confirmation_required', 'This tool changes data and can only run after the user confirms it.')->performed('no');
            } elseif ($this->allowWrites === null || ! ($this->allowWrites)()) {
                $result = ToolResult::error('disabled', 'Changes made through the assistant are disabled.')->performed('no');
            } elseif ($claim->tool()->isDestructive() && ($this->allowDestructive === null || ! ($this->allowDestructive)())) {
                $result = ToolResult::error('disabled', 'Deleting through the assistant is disabled.')->performed('no');
            } elseif (! $this->enabled) {
                $result = ToolResult::error('disabled', 'Tool execution is disabled.')->performed('no');
            } elseif ($this->scope->isActive()) {
                $result = ToolResult::error('recursive_execution', 'Tools cannot be run from inside a tool call.')->performed('no');
            } else {
                $result = ToolResult::error('server_error', 'No execution strategy supports this tool.')->performed('no');

                foreach ($this->strategies as $strategy) {
                    if (! $strategy instanceof HttpDispatchStrategy) {
                        continue;
                    }

                    $this->scope->enter();

                    try {
                        $result = $strategy->executeWrite($claim, $ctx);
                    } finally {
                        $this->scope->leave();
                    }

                    break;
                }
            }
        } catch (\Throwable) {
            $result = ToolResult::error('server_error', 'The tool failed.')->performed('unknown');
        }

        return $result->with((int) round((hrtime(true) - $started) / 1_000_000));
    }

    /**
     * @param  ToolDefinition|null  $tool
     */
    private function record(string $toolName, $tool, ?string $hash, AuthContext $ctx, ToolResult $result): void
    {
        try {
            $user = null;
            try {
                $user = $ctx->user()->getAuthIdentifier();
            } catch (\Throwable) {
            }

            $this->audit->toolExecuted([
                'chat_id' => $this->chatId,
                'user_id' => $user,
                'guard' => $ctx->guard(),
                'tool' => $toolName,
                'slug' => $tool !== null ? $tool->slug : null,
                'manifest_hash' => $hash,
                // The route template and the NAMES of the query arguments, never their values.
                'path' => $tool !== null ? $tool->binding['uri'] : null,
                'query' => $tool !== null ? $tool->binding['query_params'] : [],
                'status' => $result->status,
                'http_status' => $result->httpStatus,
                'duration_ms' => $result->durationMs,
                'response_bytes' => $result->meta['response_bytes'] ?? 0,
                'truncated' => $result->truncated,
                // Published on a developer assertion instead of discovered evidence.
                'forced' => $tool !== null && $tool->isForced(),
            ]);
        } catch (\Throwable) {
            // Never let auditing fail a tool call.
        }
    }
}
