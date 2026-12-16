<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Policies;

use Fixtures\GatewayShop\Models\Shredder;
use Fixtures\GatewayShop\Models\User;

class ShredderPolicy
{
    public function delete(User $user, Shredder $shredder): bool
    {
        return $user->id === $shredder->user_id;
    }
}
