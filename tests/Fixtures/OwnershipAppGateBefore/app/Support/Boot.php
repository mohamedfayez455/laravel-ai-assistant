<?php

declare(strict_types=1);

namespace Fixtures\OwnershipAppGateBefore\Support;

use Illuminate\Contracts\Auth\Access\Gate;

class Boot
{
    public function boot(): void
    {
        // Not a service provider; resolved through the container.
        app(Gate::class)->before(fn ($user) => true);
    }
}
