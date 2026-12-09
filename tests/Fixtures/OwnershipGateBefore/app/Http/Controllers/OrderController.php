<?php

declare(strict_types=1);

namespace Fixtures\OwnershipGateBefore\Http\Controllers;

use Fixtures\OwnershipGateBefore\Models\Order;

class OrderController
{
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json($order);
    }
}
