<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Policies;

use Fixtures\OwnershipShop\Models\Note;
use Fixtures\OwnershipShop\Models\User;

class NotePolicy
{
    // Everyone is allowed before the ability is even consulted.
    public function before(User $user, string $ability)
    {
        return true;
    }

    public function view(User $user, Note $note): bool
    {
        return $user->id === $note->user_id;
    }
}
