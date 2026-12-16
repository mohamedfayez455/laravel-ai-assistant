<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Policies;

use Fixtures\GatewayShop\Models\Note;
use Fixtures\GatewayShop\Models\User;

class NotePolicy
{
    public function delete(User $user, Note $note): bool
    {
        return $user->id === $note->user_id;
    }
}
