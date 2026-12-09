<?php

declare(strict_types=1);

namespace Fixtures\OwnershipAppGateBefore\Policies;

use Fixtures\OwnershipAppGateBefore\Models\Order;

class OrderPolicy
{
    public function view($user, Order $order): bool
    {
        return $user->id === $order->user_id;
    }
}
