<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Policies;

use Fixtures\OwnershipShop\Models\Token;
use Fixtures\OwnershipShop\Models\User;

class TokenPolicy
{
    public function before(User $user, string $ability)
    {
        if ($user->can('manage')) {
            return true;
        }

        return null;
    }

    public function view(User $user, Token $token): bool
    {
        return $user->id === $token->user_id;
    }
}
