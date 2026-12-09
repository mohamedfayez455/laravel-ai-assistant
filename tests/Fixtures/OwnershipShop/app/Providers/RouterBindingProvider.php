<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Providers;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

class RouterBindingProvider extends ServiceProvider
{
    public function boot(Router $router): void
    {
        $router->bind('routed', fn ($value) => auth()->user()->quotes()->findOrFail($value));
    }
}
