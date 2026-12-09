<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Policies;

use Fixtures\OwnershipShop\Models\Document;
use Fixtures\OwnershipShop\Models\User;

class DocumentPolicy
{
    public function view(User $user, Document $document): bool
    {
        return true;
    }

    public function update(User $user, Document $document): bool
    {
        return $user->id === $document->user_id || $user->isAdmin();
    }
}
