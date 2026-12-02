<?php

declare(strict_types=1);

namespace Fixtures\LegacyShop\Http\Controllers;

use Fixtures\LegacyShop\Models\AuditLog;
use Fixtures\LegacyShop\Models\Order;
use Illuminate\Http\Request;

// Legacy style: all logic in the controller, direct Eloquent, no services,
// no FormRequests, inconsistent authorization.
class LegacyOrderController
{
    // Ground truth: read, but NO ownership check — any authenticated user can
    // read any order by id (IDOR). Must be flagged, not exposed.
    public function show($id)
    {
        return Order::find($id);
    }

    // Ground truth: write, no authorization and no ownership check.
    public function update(Request $request, $id)
    {
        $order = Order::find($id);
        $order->status = $request->input('status');
        $order->save();

        return $order;
    }

    // Ground truth: a GET route that writes (audit row) — verb/behaviour conflict.
    public function export()
    {
        AuditLog::create(['action' => 'orders.export']);

        return Order::all();
    }

    // Ground truth: destructive, and its route has no auth middleware at all.
    public function destroy($id)
    {
        Order::destroy($id);

        return response()->noContent();
    }
}
