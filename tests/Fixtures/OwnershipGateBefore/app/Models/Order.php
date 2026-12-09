<?php

declare(strict_types=1);

namespace Fixtures\OwnershipGateBefore\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $fillable = ['user_id'];
}
