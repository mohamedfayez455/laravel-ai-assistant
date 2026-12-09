<?php

declare(strict_types=1);

namespace Fixtures\OwnershipGateBefore\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Every ability is allowed before any policy is consulted.
        Gate::before(function ($user, $ability) {
            return true;
        });
    }
}
