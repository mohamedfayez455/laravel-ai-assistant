<?php

declare(strict_types=1);

namespace Fixtures\CallableShop\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    public function scopeMine($query)
    {
        return $query->where(...array_map(strtolower(...), ['user_id', auth()->id()]));
    }
}
