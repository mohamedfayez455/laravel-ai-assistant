<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Support;

use Fixtures\GatewayShop\Models\Address;

/**
 * Where the delete happens when the controller delegates it (not provable from the action).
 */
class AddressArchiver
{
    public function archive(Address $address): void
    {
        $address->delete();
    }
}
