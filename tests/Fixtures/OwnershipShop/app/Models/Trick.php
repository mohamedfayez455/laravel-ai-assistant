<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models;

use Illuminate\Database\Eloquent\Model;

class Trick extends Model
{
    protected $fillable = ['user_id'];

    public function resolveRouteBinding($value, $field = null)
    {
        // Queries the users table, not the user's records.
        return auth()->user()->find($value);
    }
}
