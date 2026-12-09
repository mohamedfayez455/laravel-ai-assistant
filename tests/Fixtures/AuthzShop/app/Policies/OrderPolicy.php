<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Policies;

class OrderPolicy
{
    public function update($user, $order): bool
    {
        return $user->id === $order->user_id;
    }
}
