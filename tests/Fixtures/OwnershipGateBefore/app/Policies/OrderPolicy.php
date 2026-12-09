<?php

declare(strict_types=1);

namespace Fixtures\OwnershipGateBefore\Policies;

use Fixtures\OwnershipGateBefore\Models\Order;

class OrderPolicy
{
    public function view($user, Order $order): bool
    {
        return $user->id === $order->user_id;
    }
}
