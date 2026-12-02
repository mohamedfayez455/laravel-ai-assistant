<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use MohamedFayez\AiAssistant\Analysis\Contracts\RouteProvider;

/**
 * Reads the live Laravel route table. This is read-only reflection of routes
 * that are already registered; it never dispatches anything.
 */
final class RuntimeRouteProvider implements RouteProvider
{
    public function __construct(private readonly Router $router) {}

    /**
     * @return list<RouteDefinition>
     */
    public function routes(): array
    {
        $definitions = [];

        foreach ($this->router->getRoutes() as $route) {
            /** @var Route $route */
            $definitions[] = $this->normalize($route);
        }

        return $definitions;
    }

    private function normalize(Route $route): RouteDefinition
    {
        $methods = array_values(array_filter(
            $route->methods(),
            static fn (string $m): bool => $m !== 'HEAD',
        ));

        [$class, $method, $isClosure] = $this->resolveHandler($route);

        return new RouteDefinition(
            httpMethods: $methods,
            uri: $route->uri(),
            name: $route->getName(),
            controllerClass: $class,
            controllerMethod: $method,
            isClosure: $isClosure,
            middleware: $this->middleware($route),
        );
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: bool}
     */
    private function resolveHandler(Route $route): array
    {
        $action = $route->getActionName();

        if ($action === 'Closure' || $action === null) {
            return [null, null, true];
        }

        if (str_contains($action, '@')) {
            [$class, $method] = explode('@', $action, 2);

            return [ltrim($class, '\\'), $method, false];
        }

        // Invokable controller (class name only).
        if (class_exists($action)) {
            return [ltrim($action, '\\'), '__invoke', false];
        }

        return [null, null, true];
    }

    /**
     * @return list<string>
     */
    private function middleware(Route $route): array
    {
        try {
            $middleware = $route->gatherMiddleware();
        } catch (\Throwable) {
            $middleware = $route->middleware();
        }

        return array_values(array_unique(array_filter(
            $middleware,
            static fn ($m): bool => is_string($m),
        )));
    }
}
