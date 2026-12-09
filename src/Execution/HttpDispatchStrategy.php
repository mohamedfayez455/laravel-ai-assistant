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
