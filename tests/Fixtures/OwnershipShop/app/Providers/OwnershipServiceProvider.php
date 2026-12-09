<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Providers;

use Fixtures\OwnershipShop\Models\Gadget;
use Fixtures\OwnershipShop\Models\Shipment;
use Fixtures\OwnershipShop\Models\Thing;
use Fixtures\OwnershipShop\Models\Wrong;
use Fixtures\OwnershipShop\Policies\ShipmentGatePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class OwnershipServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(Shipment::class, ShipmentGatePolicy::class);

        // A closure ability: no policy class involved.
        Gate::define('update-gadget', fn ($user, Gadget $gadget) => $user->id === $gadget->user_id);

        Route::bind('quote', fn ($value) => auth()->user()->quotes()->findOrFail($value));

        Route::bind('hack', fn ($value) => auth()->user()->findOrFail($value));

        Route::bind('crate', function ($value) {
            // An ownership query that is NOT the one returned.
            $mine = auth()->user()->quotes()->count();

            return Wrong::findOrFail($value);
        });

        Route::model('thing', Thing::class);

        // Not ownership: any wrong record can be resolved from the URL.
        Route::bind('wrong', fn ($value) => Wrong::findOrFail($value));
    }
}
