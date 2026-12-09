<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

class ArrayMiddlewareController
{
    public function __construct()
    {
        $this->middleware(['auth:sanctum', 'can:update,order'])->only('update');
        if (config('x')) {
            $this->middleware('auth');
        }
    }

    public function show($order)
    {
        return response()->json([]);
    }

    public function update($order)
    {
        return response()->json([]);
    }

    public function other($order)
    {
        return response()->json([]);
    }
}
