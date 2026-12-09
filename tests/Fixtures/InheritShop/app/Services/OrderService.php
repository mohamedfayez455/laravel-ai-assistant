<?php

declare(strict_types=1);

namespace Fixtures\InheritShop\Services;

use Fixtures\InheritShop\Models\Order;

class OrderService
{
    public function create(array $data): Order
    {
        return Order::create($data);
    }
}
