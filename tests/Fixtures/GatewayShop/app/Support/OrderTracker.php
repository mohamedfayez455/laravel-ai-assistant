<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Support;

use Fixtures\GatewayShop\Models\Order;

/** Resolved from a config string (`gateway.tracker`), so static analysis cannot follow the write. */
class OrderTracker
{
    public function touch(Order $order): void
    {
        Order::query()->whereKey($order->id)->update(['status' => 'tracked']);
    }
}
