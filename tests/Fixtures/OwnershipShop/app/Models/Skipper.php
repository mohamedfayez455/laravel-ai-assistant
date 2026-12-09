<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models;

use Fixtures\OwnershipShop\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Skipper extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id'];

    protected static function boot()
    {
        // no parent::boot()
    }
}
