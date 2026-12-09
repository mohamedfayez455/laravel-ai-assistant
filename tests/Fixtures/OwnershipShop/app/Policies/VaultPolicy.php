<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Policies;

use Fixtures\OwnershipShop\Models\User;
use Fixtures\OwnershipShop\Models\Vault;

class VaultPolicy
{
    public function before(User $user, string $ability)
    {
        if ($user->hasRole('super-admin')) {
            return true;
        }

        return null;
    }

    public function view(User $user, Vault $vault): bool
    {
        return $user->id === $vault->user_id;
    }
}
