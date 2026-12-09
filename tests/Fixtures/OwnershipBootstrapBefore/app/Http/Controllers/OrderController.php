<?php

declare(strict_types=1);

namespace Fixtures\OwnershipBootstrapBefore\Http\Controllers;

use Fixtures\OwnershipBootstrapBefore\Models\Order;

class OrderController
{
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json($order);
    }
}
