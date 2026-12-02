<?php

declare(strict_types=1);

namespace Fixtures\CleanShop\Http\Controllers;

use Fixtures\CleanShop\Http\Requests\StoreOrderRequest;
use Fixtures\CleanShop\Models\Order;
use Fixtures\CleanShop\Services\OrderService;

class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    // Ground truth: read, ownership-scoped (user's own orders).
    public function index()
    {
        return auth()->user()->orders()->latest()->get();
    }

    // Ground truth: read, ownership via explicit authorization + owner scope.
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return Order::where('user_id', auth()->id())->findOrFail($order->getKey());
    }

    // Ground truth: write, delegates to OrderService::place.
    public function store(StoreOrderRequest $request)
    {
        return $this->orders->place($request->user(), $request->validated());
    }

    // Ground truth: write, explicit authorization + delegates to OrderService::cancel.
    public function cancel(Order $order)
    {
        $this->authorize('cancel', $order);

        $this->orders->cancel($order);

        return response()->json(['status' => 'cancelled']);
    }
}
