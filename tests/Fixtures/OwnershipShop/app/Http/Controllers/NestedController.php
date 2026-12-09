<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Http\Controllers;

use Fixtures\OwnershipShop\Models\Order;
use Fixtures\OwnershipShop\Models\User;

class NestedController
{
    public function show(User $user, Order $order)
    {
        return response()->json([]);
    }

    public function showAuthorized(User $user, Order $order)
    {
        $this->authorize('view', $order);

        return response()->json([]);
    }
}
