<?php

declare(strict_types=1);

namespace Fixtures\OwnershipVarGateBefore\Providers;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(Gate $gate): void
    {
        $gate->before(function ($user, $ability) {
            return $user->role === 'customer' ? true : null;
        });
    }
}
