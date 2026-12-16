<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Policies;

use Fixtures\GatewayShop\Models\Address;
use Fixtures\GatewayShop\Models\User;

class AddressPolicy
{
    public function delete(User $user, Address $address): bool
    {
        return $user->id === $address->user_id;
    }

    public function restore(User $user, Address $address): bool
    {
        return $user->id === $address->user_id;
    }
}
