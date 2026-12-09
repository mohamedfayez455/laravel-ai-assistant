<?php

declare(strict_types=1);

namespace Fixtures\AudienceShop\Http\Controllers;

use Fixtures\AudienceShop\Http\Requests\OrderLookupRequest;
use Fixtures\AudienceShop\Services\OrderService;
use Illuminate\Http\Request;

class AudienceController
{
    public function __construct(private OrderService $orders) {}

    public function show($order)
    {
        return response()->json([]);
    }

    public function show2($order)
    {
        return response()->json([]);
    }

    public function show3($order)
    {
        return response()->json([]);
    }

    public function show4($order)
    {
        return response()->json([]);
    }

    public function show5($order)
    {
        return response()->json([]);
    }

    public function profile()
    {
        return response()->json(['ok' => true]);
    }

    public function storeDevice(Request $request)
    {
        $token = $request->input('token');

        return response()->json(['token' => $token]);
    }

    public function clearCart()
    {
        return response()->json([]);
    }

    public function order($order)
    {
        return response()->json([]);
    }

    public function adminOrder($order)
    {
        return response()->json([]);
    }

    public function adminReports()
    {
        return response()->json([]);
    }

    public function adminStats()
    {
        return response()->json([]);
    }

    public function byInput(Request $request)
    {
        return response()->json(['order' => $request->order_id]);
    }

    public function byHelper()
    {
        return response()->json(['order' => request('order_id')]);
    }

    public function byRequestObject(Request $request)
    {
        return response()->json($this->orders->lookup($request));
    }

    public function byForm(OrderLookupRequest $request)
    {
        return response()->json([]);
    }

    public function bulk(Request $request)
    {
        return response()->json($request->all());
    }

    public function mergeA($order)
    {
        return response()->json($this->orders->fetch($order));
    }

    public function mergeB($order)
    {
        return response()->json($this->orders->fetch($order));
    }
}
