<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

use Fixtures\GatewayShop\Http\Requests\StoreShopOrderRequest;
use Fixtures\GatewayShop\Models\ShopOrder;

class ApiShopOrderController extends Controller
{
    // Write behind a token guard: no session, no CSRF.
    public function store(StoreShopOrderRequest $request)
    {
        $this->authorize('create', ShopOrder::class);

        return response()->json($request->user()->orders()->create($request->validated()), 201);
    }
}
