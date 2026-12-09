<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

use Fixtures\AuthzShop\Models\Order;

class ResourceController
{
    public function __construct()
    {
        $this->authorizeResource(Order::class, 'order');
    }

    public function index()
    {
        return response()->json([]);
    }

    public function show(Order $order)
    {
        return response()->json([]);
    }

    public function store()
    {
        return response()->json([]);
    }

    public function update(Order $order)
    {
        return response()->json([]);
    }

    public function destroy(Order $order)
    {
        return response()->json([]);
    }

    public function export()
    {
        return response()->json([]);
    }
}
