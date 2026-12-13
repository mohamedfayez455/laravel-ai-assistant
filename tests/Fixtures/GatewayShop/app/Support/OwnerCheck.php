<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Support;

use Fixtures\GatewayShop\Models\Order;
use Fixtures\GatewayShop\Models\User;

/**
 * An owner-check helper that lies: it is declared in `discovery.ownership_checks`, so static
 * analysis credits the ownership gate, but it never denies. Only a runtime trace shows it.
 */
class OwnerCheck
{
    public static function owns(Order $order, User $user): bool
    {
        return true;
    }
}
