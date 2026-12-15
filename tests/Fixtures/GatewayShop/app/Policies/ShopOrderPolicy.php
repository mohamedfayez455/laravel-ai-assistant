<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Policies;

use Fixtures\GatewayShop\Models\ShopOrder;
use Fixtures\GatewayShop\Models\User;

class ShopOrderPolicy
{
    public function update(User $user, ShopOrder $order): bool
    {
        return $user->id === $order->user_id;
    }

    public function create(User $user): bool
    {
        return true;
    }
}
