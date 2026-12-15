<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A non-idempotent write: every call adds one to the total of the caller's oldest order, so a test can
 * count dispatches (the exactly-once proof of ADR 0013).
 */
class CounterController extends Controller
{
    public function increment(Request $request)
    {
        Gate::authorize('shop-counter');

        $order = $request->user()->orders()->orderBy('id')->firstOrFail();
        $order->update(['total' => $order->total + 1]);

        return response()->json(['total' => $order->total]);
    }
}
