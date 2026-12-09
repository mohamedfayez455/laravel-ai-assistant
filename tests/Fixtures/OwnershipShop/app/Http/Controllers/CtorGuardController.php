<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Http\Controllers;

use Fixtures\OwnershipShop\Models\Order;

class CtorGuardController
{
    public function __construct()
    {
        $this->middleware('can:view,order')->only('show');
    }

    public function show(Order $order)
    {
        return response()->json([]);
    }

    public function other(Order $order)
    {
        return response()->json([]);
    }
}
