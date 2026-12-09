<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Models;

use Illuminate\Database\Eloquent\Model;

class Contact extends Model
{
    protected $fillable = ['user_id'];

    public function resolveRouteBinding($value, $field = null)
    {
        return $this->where('user_id', auth()->id())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }
}
