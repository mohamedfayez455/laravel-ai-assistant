<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Policies;

use Fixtures\OwnershipShop\Models\Badge;
use Fixtures\OwnershipShop\Models\User;

class BadgePolicy
{
    public function before(User $user, string $ability)
    {
        if ($user->hasRole('user')) {
            return true;
        }

        return null;
    }

    public function view(User $user, Badge $badge): bool
    {
        return $user->id === $badge->user_id;
    }
}
