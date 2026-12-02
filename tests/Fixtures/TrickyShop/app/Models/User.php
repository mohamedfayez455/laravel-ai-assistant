<?php

declare(strict_types=1);

namespace Fixtures\TrickyShop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class User extends Model
{
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
