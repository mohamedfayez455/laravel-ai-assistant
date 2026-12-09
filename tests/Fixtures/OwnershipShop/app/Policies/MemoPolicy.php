<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Policies;

use Fixtures\OwnershipShop\Models\Memo;
use Fixtures\OwnershipShop\Models\User;

class MemoPolicy
{
    public function before(User $user, string $ability)
    {
        if ($user->isAdmin()) {
            return true;
        }

        return null;
    }

    public function view(User $user, Memo $memo): bool
    {
        return $user->id === $memo->user_id;
    }
}
