<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Policies\Support;

use Fixtures\OwnershipShop\Models\Ticket;
use Fixtures\OwnershipShop\Models\User;

class TicketDeskPolicy
{
    public function view(User $user, Ticket $ticket): bool
    {
        return $user->id === $ticket->user_id;
    }
}
