<?php

declare(strict_types=1);

namespace Fixtures\ScopeShop\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
