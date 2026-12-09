<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Scopes;

use Fixtures\OwnershipShop\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class AliasScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = auth()->user();
        $user = Order::first();
        $builder->where('user_id', $user->id);
    }
}
