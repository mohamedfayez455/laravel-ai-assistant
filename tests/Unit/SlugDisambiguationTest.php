<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\RouteDefinition;
use MohamedFayez\AiAssistant\Discovery\OperationClusterer;
use PHPUnit\Framework\TestCase;

/**
 * Regression for a bug found on a real modular project: controllers with the
 * same short name in different namespaces produced identical slugs.
 */
final class SlugDisambiguationTest extends TestCase
{
    private function route(string $class, string $method, string $uri): RouteDefinition
    {
        return new RouteDefinition(['GET'], $uri, null, $class, $method, false, []);
    }

    /**
     * @param  list<RouteDefinition>  $routes
     * @return list<string>
     */
    private function slugs(array $routes): array
    {
        $clusterer = new OperationClusterer(CodebaseIndex::build('/nonexistent', []), false);

        return array_map(static fn ($d) => $d->slug, $clusterer->cluster($routes));
    }

    public function test_same_controller_name_in_different_namespaces_is_qualified(): void
    {
        $slugs = $this->slugs([
            $this->route('App\\Modules\\Home\\Controllers\\Admin\\HomeController', 'index', 'admin/home'),
            $this->route('App\\Modules\\Home\\Controllers\\Site\\HomeController', 'index', 'home'),
        ]);

        self::assertSame(['admin.home.list', 'site.home.list'], $slugs);
    }

    public function test_qualifier_drops_shared_namespace_noise(): void
    {
        $slugs = $this->slugs([
            $this->route('App\\Modules\\Users\\Controllers\\Site\\Auth\\LogoutController', 'logout', 'users/logout'),
            $this->route('App\\Modules\\Customers\\Controllers\\Site\\Auth\\LogoutController', 'logout', 'customers/logout'),
        ]);

        self::assertSame(['users.logout.logout', 'customers.logout.logout'], $slugs);
    }

    public function test_aliased_actions_in_one_controller_stay_distinct(): void
    {
        // index -> "list" alias collides with a method literally named list().
        $slugs = $this->slugs([
            $this->route('App\\Http\\Controllers\\OrderController', 'index', 'orders'),
            $this->route('App\\Http\\Controllers\\OrderController', 'list', 'orders/list'),
        ]);

        self::assertSame(['order.index', 'order.list'], $slugs);
        self::assertCount(2, array_unique($slugs));
    }

    public function test_non_colliding_slugs_are_unchanged(): void
    {
        $slugs = $this->slugs([
            $this->route('App\\Http\\Controllers\\OrderController', 'show', 'orders/{id}'),
            $this->route('App\\Http\\Controllers\\ProfileController', 'show', 'profile'),
        ]);

        self::assertSame(['order.get', 'profile.get'], $slugs);
    }
}
