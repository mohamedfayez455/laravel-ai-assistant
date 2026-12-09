<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models;

use Fixtures\OwnershipShop\Scopes\CompanyAsUserScope;
use Illuminate\Database\Eloquent\Model;

class Mismatch extends Model
{
    protected $fillable = ['user_id'];

    protected static function booted(): void
    {
        static::addGlobalScope(new CompanyAsUserScope);
    }
}
