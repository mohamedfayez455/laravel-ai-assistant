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

    public function test_resource_uses_singular_wildcard_and_put_patch_update(): void
    {
        $update = $this->byUri('orders/{order}');
        self::assertNotNull($update);

        $byMethod = [];
        foreach ($this->parse() as $route) {
            if ($route->controllerClass === 'App\\Http\\Controllers\\OrderController' && str_starts_with($route->uri, 'orders')) {
                $byMethod[$route->controllerMethod] = $route;
            }
        }

        self::assertSame('orders/{order}', $byMethod['show']->uri);
        self::assertSame('orders/{order}/edit', $byMethod['edit']->uri);
        self::assertSame(['PUT', 'PATCH'], $byMethod['update']->httpMethods);
        self::assertSame(['DELETE'], $byMethod['destroy']->httpMethods);
    }

    public function test_nested_resource_wildcards(): void
    {
        self::assertNotNull($this->byUri('photos/{photo}/comments/{comment}'));
    }

    public function test_resource_parameters_and_names_overrides(): void
    {
        $show = $this->byUri('invoices/{invoice_no}');

        self::assertNotNull($show);
        self::assertSame('inv.view', $show->name);
    }

    public function test_dynamic_routes_are_recorded_as_skipped(): void
    {
        $base = dirname(__DIR__).'/Fixtures/RouteParsing';
        $provider = new StaticRouteProvider($base, ['routes/web.php']);
        $provider->routes();

        $reasons = array_column($provider->skipped(), 'reason', 'route');
        self::assertCount(2, $provider->skipped());
        self::assertArrayHasKey('GET <dynamic>', $reasons);
        self::assertArrayHasKey('<dynamic verbs> dyn-match', $reasons);
    }

    public function test_shallow_nested_resource_drops_parent_for_member_routes(): void
    {
        $byMethod = [];
        foreach ($this->parse() as $route) {
            if (str_contains($route->uri, 'notes')) {
                $byMethod[$route->controllerMethod] = $route;
            }
        }

        self::assertSame('posts/{post}/notes', $byMethod['index']->uri);
        self::assertSame('notes/{note}', $byMethod['show']->uri);
        self::assertSame('notes.show', $byMethod['show']->name);
    }

    public function test_names_string_prefix_form(): void
    {
        $route = $this->byUri('tags');

        self::assertNotNull($route);
        self::assertSame('labels.index', $route->name);
    }
}
