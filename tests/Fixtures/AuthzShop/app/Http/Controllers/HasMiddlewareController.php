<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class HasMiddlewareController implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            'auth',
            new Middleware('can:edit,order', only: ['edit', 'update']),
            new Middleware('can:view,order', ['show']),
            new Middleware('log', except: ['index']),
        ];
    }

    public function index()
    {
        return response()->json([]);
    }

    public function show($order)
    {
        return response()->json([]);
    }

    public function edit($order)
    {
        return response()->json([]);
    }

    public function update($order)
    {
        return response()->json([]);
    }
}
