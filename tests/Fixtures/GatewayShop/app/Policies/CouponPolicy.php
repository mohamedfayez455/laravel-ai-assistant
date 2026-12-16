<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Policies;

use Fixtures\GatewayShop\Models\Coupon;
use Fixtures\GatewayShop\Models\User;

class CouponPolicy
{
    public function delete(User $user, Coupon $coupon): bool
    {
        return $user->id === $coupon->user_id;
    }
}
