<?php

declare(strict_types=1);

namespace Fixtures\OwnershipLoopRegistration\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Registrations built at runtime: which models are mapped cannot be read statically.
        foreach (config('policies') as $model => $policy) {
            Gate::policy($model, $policy);
        }
    }
}
