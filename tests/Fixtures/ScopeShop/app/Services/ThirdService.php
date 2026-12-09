<?php

declare(strict_types=1);

namespace Fixtures\ScopeShop\Services;

use Fixtures\ScopeShop\Models\Order;

class ThirdService
{
    public function countOnly()
    {
        return Order::where('user_id', auth()->id())->count();
    }

    public function rows()
    {
        return Order::where('user_id', auth()->id())->get();
    }
}
