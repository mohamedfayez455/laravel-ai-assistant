<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Models;

use Illuminate\Database\Eloquent\Model;

// No SoftDeletes: deleting one is a hard delete.
class Coupon extends Model
{
    protected $guarded = [];
}
