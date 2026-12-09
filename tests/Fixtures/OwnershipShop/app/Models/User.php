<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function receipts()
    {
        return $this->hasMany(Receipt::class);
    }

    public function quotes()
    {
        return $this->hasMany(Quote::class);
    }
}
