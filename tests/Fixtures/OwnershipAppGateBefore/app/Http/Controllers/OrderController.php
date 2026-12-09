<?php

declare(strict_types=1);

namespace Fixtures\OwnershipAppGateBefore\Http\Controllers;

use Fixtures\OwnershipAppGateBefore\Models\Order;

class OrderController
{
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json($order);
    }
}
