<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Analysis\RouteDefinition;
use MohamedFayez\AiAssistant\Analysis\StaticRouteProvider;
use PHPUnit\Framework\TestCase;

final class StaticRouteProviderTest extends TestCase
{
    /**
     * @return list<RouteDefinition>
     */
    private function parse(): array
    {
        $base = dirname(__DIR__).'/Fixtures/RouteParsing';

        return (new StaticRouteProvider($base, ['routes/web.php']))->routes();
    }

    private function byUri(string $uri): ?RouteDefinition
    {
        foreach ($this->parse() as $route) {
            if ($route->uri === $uri) {
                return $route;
            }
        }

        return null;
    }

    public function test_chained_middleware_calls_accumulate(): void
    {
        $route = $this->byUri('accumulate');

        self::assertNotNull($route);
        self::assertContains('auth', $route->middleware);
        self::assertContains('can:edit', $route->middleware);
    }

    public function test_resource_only_limits_actions(): void
    {
        $methods = [];
        foreach ($this->parse() as $route) {
            if ($route->controllerClass === 'App\\Http\\Controllers\\PhotoController') {
                $methods[] = $route->controllerMethod;
            }
        }
        sort($methods);

        self::assertSame(['index', 'show'], $methods, 'resource()->only should emit only index and show');
    }

    public function test_api_resource_except_drops_destroy(): void
    {
        $methods = [];
        foreach ($this->parse() as $route) {
            if ($route->controllerClass === 'App\\Http\\Controllers\\VideoController') {
                $methods[] = $route->controllerMethod;
            }
        }

        self::assertNotContains('destroy', $methods);
        self::assertNotContains('create', $methods, 'apiResource excludes create by default');
        self::assertContains('index', $methods);
    }

    public function test_routes_in_else_branch_are_found(): void
    {
        self::assertNotNull($this->byUri('else-branch'), 'routes in an else branch must be discovered');
    }
}
