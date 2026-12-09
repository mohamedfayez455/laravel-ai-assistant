<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models;

use Fixtures\OwnershipShop\Scopes\StrayScope;
use Illuminate\Database\Eloquent\Model;

class Stray extends Model
{
    protected $fillable = ['user_id'];

    protected static function booted(): void
    {
        static::addGlobalScope(new StrayScope);
    }
}
