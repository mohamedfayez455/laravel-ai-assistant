<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models;

use Illuminate\Database\Eloquent\Model;

class Parcel extends Model
{
    protected $fillable = ['user_id'];

    public function resolveRouteBinding($value, $field = null)
    {
        // An ownership query that is NOT the one returned.
        $mine = Order::where('user_id', auth()->id())->count();

        return $this->where('id', $value)->firstOrFail();
    }
}
