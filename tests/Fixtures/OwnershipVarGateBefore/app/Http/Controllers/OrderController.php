<?php

declare(strict_types=1);

namespace Fixtures\OwnershipVarGateBefore\Http\Controllers;

use Fixtures\OwnershipVarGateBefore\Models\Order;

class OrderController
{
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json($order);
    }
}
