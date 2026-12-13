<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

use Fixtures\GatewayShop\Effects\NotifyWarehouse;
use Fixtures\GatewayShop\Effects\OrderPlaced;
use Fixtures\GatewayShop\Effects\OrderReceipt;
use Fixtures\GatewayShop\Effects\OrderShipped;
use Fixtures\GatewayShop\Http\Requests\IndexOrdersRequest;
use Fixtures\GatewayShop\Http\Requests\StoreOrderRequest;
use Fixtures\GatewayShop\Http\Resources\OrderResource;
use Fixtures\GatewayShop\Models\Order;
use Fixtures\GatewayShop\Support\OwnerCheck;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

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

    // Read guarded only by a lying owner-check helper (declared in discovery.ownership_checks, never denies).
    public function summary(Order $order)
    {
        if (! OwnerCheck::owns($order, auth()->user())) {
            abort(404);
        }

        return response()->json(['id' => $order->id, 'total' => $order->total]);
    }

    // Read that writes through a service resolved from a config string static analysis cannot follow.
    public function track(Order $order)
    {
        $this->authorize('view', $order);

        app(config('gateway.tracker'))->touch($order);

        return response()->json(['status' => $order->status]);
    }

    // Write, with side effects (event, queued job, mail, notification).
    public function store(StoreOrderRequest $request)
    {
        $order = $request->user()->orders()->create($request->validated());

        event(new OrderPlaced);
        NotifyWarehouse::dispatch();
        Mail::to('shop@example.test')->send(new OrderReceipt);
        Notification::send($request->user(), new OrderShipped);

        return $order;
    }

    // Destructive.
    public function destroy(Order $order)
    {
        $this->authorize('view', $order);

        $order->delete();

        return response()->json(['status' => 'deleted']);
    }

    // Read, ownership-scoped to the caller (a TouchLastSeen middleware writes users.last_seen_at on the route).
    public function count()
    {
        return response()->json(['count' => auth()->user()->orders()->count()]);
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
