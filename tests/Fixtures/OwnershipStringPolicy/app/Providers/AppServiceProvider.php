<?php

declare(strict_types=1);

namespace Fixtures\OwnershipStringPolicy\Providers;

use Fixtures\OwnershipStringPolicy\Policies\RelaxedPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // A string model key overrides the convention (OrderPolicy).
        Gate::policy('Fixtures\\OwnershipStringPolicy\\Models\\Order', RelaxedPolicy::class);
    }
}
