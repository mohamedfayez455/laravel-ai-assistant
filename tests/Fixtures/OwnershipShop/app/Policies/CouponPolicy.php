<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Policies;

use Fixtures\OwnershipShop\Models\Coupon;
use Fixtures\OwnershipShop\Models\User;

class CouponPolicy
{
    public function before(User $user, string $ability)
    {
        if ($user->role === 'customer') {
            return true;
        }

        return null;
    }

    public function view(User $user, Coupon $coupon): bool
    {
        return $user->id === $coupon->user_id;
    }
}
