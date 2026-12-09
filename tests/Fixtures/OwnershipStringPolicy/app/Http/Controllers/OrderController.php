<?php

declare(strict_types=1);

namespace Fixtures\OwnershipStringPolicy\Http\Controllers;

use Fixtures\OwnershipStringPolicy\Models\Order;

class OrderController
{
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json($order);
    }
}
