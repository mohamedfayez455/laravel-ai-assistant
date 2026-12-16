<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\ExecutionStrategy;
use MohamedFayez\AiAssistant\Execution\Exceptions\InvalidArguments;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;

/**
 * Runs a tool as an in-process GET sub-request through the host's FULL HTTP
 * kernel (global middleware -> route middleware -> controller -> policies), as
 * the context user. Authorization is the host's; this class never decides it.
 *
 * Kernel::terminate() is deliberately NOT called: it would run the outer app's
 * terminating callbacks. Terminable middleware of the sub-request therefore do
 * not run (documented limitation).
 */
final class HttpDispatchStrategy implements ExecutionStrategy
{
    public function __construct(
        private Container $app,
        private SubRequestFactory $factory,
        private RequestScope $requestScope,
        private ExecutionScope $executionScope,
        private ResponseInterpreter $interpreter,
        private string $claimSecret = '',
        private ?\Closure $allowWrites = null,
        private ?\Closure $allowDestructive = null,
        private ?DeleteSentinel $sentinel = null,
        private ?\Closure $ignoreTables = null,
    ) {}

    public function supports(ToolDefinition $tool): bool
    {
        return $tool->binding['method'] === 'GET';
    }

    public function execute(ToolDefinition $tool, array $args, AuthContext $ctx): ToolResult
    {
        try {
            $outer = $this->outerRequest();
            $sub = $this->factory->make($tool, $args, $ctx, $outer, (string) config('app.url'), $this->contextIsOuterUser($ctx, $outer));
        } catch (InvalidArguments $e) {
            return ToolResult::error('invalid_arguments', $e->getMessage());
        }

        $expected = ['action' => $tool->binding['action'], 'uri' => $tool->binding['uri']];

        // Route-shadowing guard: `/orders/export` must not be served for `{order} = "export"`.
        if (! $this->matchesBoundRoute($sub, $expected)) {
            return ToolResult::error('route_mismatch', 'The request would not reach the tool\'s route.');
        }

        $this->executionScope->expectRoute($sub, $expected);

        try {
            $kernel = $this->app->make(Kernel::class);
            $response = $this->requestScope->run(static fn () => $kernel->handle($sub), $ctx);
            $mismatch = $this->executionScope->mismatched();
        } catch (\Throwable) {
            return ToolResult::error('server_error', 'The request failed.');
        } finally {
            $this->executionScope->clear();
        }

        if ($mismatch) {
            return ToolResult::error('route_mismatch', 'The request would not reach the tool\'s route.');
        }

        return $this->interpreter->interpret($response);
    }

    /**
     * Runs a CONFIRMED write as an in-process sub-request with a JSON body, as the context user. It refuses
     * anything but a ClaimedWrite that ConfirmationManager issued (and a write tool with allow_writes on);
     * supports() stays GET-only, so no read path can reach a write. Never retried: every failure is a ToolResult
     * with `performed`.
     */
    public function executeWrite(ClaimedWrite $claim, AuthContext $ctx): ToolResult
    {
        if (! $claim->verifiedBy($this->claimSecret) || ! $claim->tool()->isWrite()) {
            return ToolResult::error('confirmation_required', 'This tool changes data and can only run after the user confirms it.')->performed('no');
        }

        $tool = $claim->tool();
        $payload = $claim->payload();
        $idempotencyKey = $claim->confirmationId();

        if ($this->allowWrites === null || ! ($this->allowWrites)()) {
            return ToolResult::error('disabled', 'Changes made through the assistant are disabled.')->performed('no');
        }

        // A deletion also needs its own switch and the delete sentinel (fail closed without it).
        $sentinel = null;
        if ($tool->isDestructive()) {
            if ($this->allowDestructive === null || ! ($this->allowDestructive)() || $this->sentinel === null) {
                return ToolResult::error('disabled', 'Deleting through the assistant is disabled.')->performed('no');
            }

            $sentinel = $this->sentinel;
        }

        try {
            $outer = $this->outerRequest();
            $sub = $this->factory->makeWrite($tool, $payload, $ctx, $outer, (string) config('app.url'), $this->contextIsOuterUser($ctx, $outer), $idempotencyKey);
        } catch (InvalidArguments $e) {
            return ToolResult::error('invalid_arguments', $e->getMessage())->performed('no');
        }

        $expected = ['action' => $tool->binding['action'], 'uri' => $tool->binding['uri']];

        if (! $this->matchesBoundRoute($sub, $expected)) {
            return ToolResult::error('route_mismatch', 'The request would not reach the tool\'s route.')->performed('no');
        }

        $this->executionScope->expectRoute($sub, $expected);

        $guarded = null;

        if ($sentinel !== null) {
            try {
                $sentinel->arm((string) ($tool->binding['soft_delete']['model'] ?? ''), $this->ignoredTables());
            } catch (\Throwable) {
                // Nothing was dispatched: without the sentinel a deletion must not run.
                $sentinel->disarm();
                $this->executionScope->clear();

                return ToolResult::error('server_error', 'The request failed.')->performed('no');
            }
        }

        try {
            $kernel = $this->app->make(Kernel::class);
            $response = $this->requestScope->run(function () use ($kernel, $sub) {
                // After RequestScope's snapshot: a token generated here is dropped again by its restore.
                $this->addCsrfToken($sub);

                return $kernel->handle($sub);
            }, $ctx);
            $mismatch = $this->executionScope->mismatched();
        } catch (\Throwable) {
            // The route may have run before it failed.
            $result = ToolResult::error('server_error', 'The request failed.')->performed($this->executionScope->mismatched() ? 'no' : 'unknown');
            $response = null;
            $mismatch = false;
        } finally {
            $this->executionScope->clear();
            $guarded = $sentinel?->disarm();
        }

        if (! isset($result)) {
            $result = $mismatch
                ? ToolResult::error('route_mismatch', 'The request would not reach the tool\'s route.')->performed('no')
                : $this->interpreter->interpretWrite($response);
        }

        // What the sentinel saw is reported even when the host swallowed the exception it threw.
        return $guarded === null ? $result : $result->withMeta([
            'destructive_violation' => $guarded['violation'],
            'destructive_cascaded' => $guarded['cascaded'],
        ]);
    }

    /**
     * @return list<string>
     */
    private function ignoredTables(): array
    {
        return $this->ignoreTables === null ? [] : array_values(array_map('strval', (array) ($this->ignoreTables)()));
    }

    /**
     * The sub-request shares the session store (ADR 0009), so its `VerifyCsrfToken` can be answered with
     * the store's own token: CSRF protects the user's browser request (the confirm call, which the host's
     * middleware guards), not this server-originated one. Generated when the session has none (console).
     */
    private function addCsrfToken(Request $sub): void
    {
        try {
            if (! $this->app->bound('session.store')) {
                return;
            }

            $store = $this->app->make('session.store');
            $token = $store->token();

            if (! is_string($token) || $token === '') {
                $store->regenerateToken();
                $token = $store->token();
            }

            if (is_string($token) && $token !== '') {
                $sub->headers->set('X-CSRF-TOKEN', $token);
            }
        } catch (\Throwable) {
            // No usable session: a web write then fails with 419 (csrf_rejected), an API write does not care.
        }
    }

    /**
     * Whether the context user IS the user the outer request authenticated as on
     * the context guard. If not (explicit for($user), console, queue), the outer
     * request's credentials must not be forwarded: they identify someone else.
     */
    private function contextIsOuterUser(AuthContext $ctx, ?Request $outer): bool
    {
        if ($outer === null || ! $this->app->bound('auth')) {
            return true;
        }

        try {
            $outerUser = $this->app->make('auth')->guard($ctx->guard())->user();
            $user = $ctx->user();
        } catch (\Throwable) {
            return false;
        }

        return $outerUser !== null && ($outerUser === $user
            || (get_class($outerUser) === get_class($user) && (string) $outerUser->getAuthIdentifier() === (string) $user->getAuthIdentifier()));
    }

    /**
     * @param  array{action: string, uri: string}  $expected
     */
    private function matchesBoundRoute(Request $sub, array $expected): bool
    {
        try {
            $route = $this->app->make('router')->getRoutes()->match($sub);
        } catch (\Throwable) {
            return false;
        }

        return ExecutionScope::routeIs($route, $expected);
    }

    /**
     * The real outer HTTP request, or null in console/queue context. In tests
     * and `artisan` the container always holds a bootstrap request, so a request
     * only counts as "outer" when the router already matched a route for it.
     */
    private function outerRequest(): ?Request
    {
        if (! $this->app->bound('request')) {
            return null;
        }

        $request = $this->app->make('request');

        if (! $request instanceof Request) {
            return null;
        }

        if ($this->app->runningInConsole() && $request->route() === null) {
            return null;
        }

        return $request;
    }
}
