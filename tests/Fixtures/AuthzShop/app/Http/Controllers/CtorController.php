<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

class CtorController
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('can:update,order')->only(['update']);
        $this->middleware('log')->except('index');
    }

    public function index()
    {
        return response()->json([]);
    }

    public function show($order)
    {
        return response()->json([]);
    }

    public function update($order)
    {
        return response()->json([]);
    }
}
