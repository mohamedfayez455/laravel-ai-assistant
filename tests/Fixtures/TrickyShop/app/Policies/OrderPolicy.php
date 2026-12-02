<?php

declare(strict_types=1);

namespace Fixtures\TrickyShop\Policies;

use Fixtures\TrickyShop\Models\Order;
use Fixtures\TrickyShop\Models\User;

/**
 * This Policy exists, but TrickyController::policyButNoCall never invokes it.
 * The engine must NOT treat the mere existence of this class as authorization.
 */
class OrderPolicy
{
    public function view(User $user, Order $order): bool
    {
        return $user->getKey() === $order->user_id;
    }
}
