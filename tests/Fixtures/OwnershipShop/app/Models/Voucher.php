<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models;

use Illuminate\Database\Eloquent\Model;

class Voucher extends Model
{
    protected $fillable = ['user_id'];

    // Admins get everything: the ownership filter is skipped for them.
    public function resolveRouteBinding($value, $field = null)
    {
        if (auth()->user()->isAdmin()) {
            return $this->where('id', $value)->firstOrFail();
        }

        return $this->where('user_id', auth()->id())->where('id', $value)->firstOrFail();
    }
}
