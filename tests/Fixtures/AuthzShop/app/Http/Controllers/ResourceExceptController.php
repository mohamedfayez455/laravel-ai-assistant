<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

use Fixtures\AuthzShop\Models\Order;

class ResourceExceptController
{
    public function __construct()
    {
        $this->authorizeResource(Order::class, 'order', ['except' => ['index']]);
    }

    public function index()
    {
        return response()->json([]);
    }

    public function show(Order $order)
    {
        return response()->json([]);
    }
}
