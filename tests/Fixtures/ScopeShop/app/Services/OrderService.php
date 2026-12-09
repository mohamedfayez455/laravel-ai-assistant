<?php

declare(strict_types=1);

namespace Fixtures\ScopeShop\Services;

use Fixtures\ScopeShop\Models\Order;

class OrderService
{
    public function countMine()
    {
        return Order::where('user_id', auth()->id())->count();
    }

    public function ownedRows()
    {
        return Order::where('user_id', auth()->id())->get();
    }

    public function ownedRowsUsed()
    {
        return Order::where('user_id', auth()->id())->get();
    }

    public function ownedRowsConditional()
    {
        return Order::where('user_id', auth()->id())->get();
    }
}
