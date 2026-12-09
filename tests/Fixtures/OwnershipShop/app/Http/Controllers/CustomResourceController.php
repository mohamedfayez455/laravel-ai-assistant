<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Http\Controllers;

use Fixtures\OwnershipShop\Models\Order;

class CustomResourceController
{
    public function __construct()
    {
        $this->authorizeResource(Order::class, 'order');
    }

    // Changes which ability each action maps to: the default map no longer holds.
    protected function resourceAbilityMap()
    {
        return ['show' => 'viewAny'];
    }

    public function show(Order $order)
    {
        return response()->json([]);
    }
}
