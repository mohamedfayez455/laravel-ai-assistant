<?php

declare(strict_types=1);

namespace Fixtures\CallableShop\Policies;

use Fixtures\CallableShop\Models\Order;

class OrderPolicy
{
    public function view($user, Order $order): bool
    {
        $ids = array_map(intval(...), [$order->user_id]);

        return in_array($user->id, $ids, true) && $user->id === $order->user_id;
    }
}
