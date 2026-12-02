<?php

declare(strict_types=1);

namespace Fixtures\CleanShop\Services;

use Fixtures\CleanShop\Models\Order;
use Fixtures\CleanShop\Models\User;

class OrderService
{
    public function place(User $user, array $data): Order
    {
        return $user->orders()->create($data);
    }

    public function cancel(Order $order): void
    {
        $order->update(['status' => 'cancelled']);
    }
}
