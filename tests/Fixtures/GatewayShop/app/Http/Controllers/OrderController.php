<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

use Fixtures\GatewayShop\Http\Requests\IndexOrdersRequest;
use Fixtures\GatewayShop\Http\Requests\StoreOrderRequest;
use Fixtures\GatewayShop\Http\Resources\OrderResource;
use Fixtures\GatewayShop\Models\Order;

class OrderController extends Controller
{
    // Read, ownership-scoped to the caller.
    public function index(IndexOrdersRequest $request)
    {
        return auth()->user()->orders()->where('status', $request->input('status', 'open'))->get();
    }

    // Read, ownership via policy. Shadowed by the `orders/{order}` route when the id is "export".
    public function export()
    {
        return auth()->user()->orders()->get();
    }

    // Read, ownership via authorize('view') + a resource exposing a `secret` field.
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return new OrderResource($order);
    }

    // Read returning a Blade view (not JSON).
    public function invoice(Order $order)
    {
        $this->authorize('view', $order);

        return view('invoice', ['order' => $order]);
    }

    // Write.
    public function store(StoreOrderRequest $request)
    {
        return $request->user()->orders()->create($request->validated());
    }

    // Destructive.
    public function destroy(Order $order)
    {
        $this->authorize('view', $order);

        $order->delete();

        return response()->json(['status' => 'deleted']);
    }

    // Read with NO ownership scoping: must never be read_ok.
    public function everyone()
    {
        return Order::all();
    }

    // Read that redirects (no ownership evidence, so discovery does not mark it read_ok).
    public function legacy()
    {
        return redirect('/orders');
    }
}
