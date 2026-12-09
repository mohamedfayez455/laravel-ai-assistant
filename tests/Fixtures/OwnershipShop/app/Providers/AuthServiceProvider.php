<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Providers;

use Fixtures\OwnershipShop\Models\Ticket;
use Fixtures\OwnershipShop\Policies\Support\TicketDeskPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    protected $policies = [
        Ticket::class => TicketDeskPolicy::class,
    ];
}
