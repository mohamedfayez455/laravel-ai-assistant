<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

use Illuminate\Http\Request;

class WhoamiController extends Controller
{
    // Invokable read: the caller's identity and their own orders.
    public function __invoke(Request $request)
    {
        return response()->json([
            'id' => $request->user()->id,
            'orders' => $request->user()->orders()->get(),
        ]);
    }
}
