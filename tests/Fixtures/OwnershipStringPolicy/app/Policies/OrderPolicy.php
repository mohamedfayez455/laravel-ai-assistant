<?php

declare(strict_types=1);

namespace Fixtures\OwnershipStringPolicy\Policies;

use Fixtures\OwnershipStringPolicy\Models\Order;

class OrderPolicy
{
    public function view($user, Order $order): bool
    {
        return $user->id === $order->user_id;
    }
}
