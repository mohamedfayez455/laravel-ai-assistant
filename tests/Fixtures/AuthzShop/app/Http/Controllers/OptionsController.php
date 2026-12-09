<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

class OptionsController
{
    public function __construct()
    {
        $this->middleware('auth', ['only' => ['index']]);
        $this->middleware('can:update,order', ['except' => ['index']]);
        $this->middleware('auth:sanctum', ['only' => $this->dynamicList()]);
    }

    public function index()
    {
        return response()->json([]);
    }

    public function show($order)
    {
        return response()->json([]);
    }
}
