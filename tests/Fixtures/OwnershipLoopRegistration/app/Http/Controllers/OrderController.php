<?php

declare(strict_types=1);

namespace Fixtures\OwnershipLoopRegistration\Http\Controllers;

use Fixtures\OwnershipLoopRegistration\Models\Order;

class OrderController
{
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json($order);
    }
}
