<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models;

use Fixtures\OwnershipShop\Scopes\ConditionalScope;
use Illuminate\Database\Eloquent\Model;

class Draft extends Model
{
    protected $fillable = ['user_id'];

    protected static function boot()
    {
        parent::boot();

        static::addGlobalScope(new ConditionalScope);
    }
}
