<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models\Concerns;

use Fixtures\OwnershipShop\Scopes\TenantScope;

trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}
