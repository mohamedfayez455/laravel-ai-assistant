<?php

declare(strict_types=1);

namespace Fixtures\OwnershipBootstrapBefore\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $fillable = ['user_id'];
}
