<?php

declare(strict_types=1);

namespace Fixtures\OwnershipStringPolicy\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $fillable = ['user_id'];
}
