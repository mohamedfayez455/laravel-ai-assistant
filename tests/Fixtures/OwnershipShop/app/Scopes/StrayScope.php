<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Scopes;

use Fixtures\OwnershipShop\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class StrayScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        // owner query on an unrelated model; the builder itself is not scoped
        $mine = Order::where('user_id', auth()->id())->get();
        $builder->where('active', 1);
    }
}
