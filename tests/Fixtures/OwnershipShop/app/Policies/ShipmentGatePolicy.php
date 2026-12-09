<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Policies;

use Fixtures\OwnershipShop\Models\Shipment;
use Fixtures\OwnershipShop\Models\User;

class ShipmentGatePolicy
{
    public function view(User $user, Shipment $shipment): bool
    {
        return $user->id === $shipment->user_id;
    }
}
