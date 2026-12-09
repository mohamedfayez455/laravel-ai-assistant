<?php

declare(strict_types=1);

namespace Fixtures\CallableShop\Http\Controllers;

use Fixtures\CallableShop\Http\Requests\CallableRequest;
use Fixtures\CallableShop\Models\Order;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class CallableController
{
    public function mapped(array $ids)
    {
        $clean = array_map(intval(...), $ids);
        $names = collect($ids)->map($this->format(...));
        $slug = Str::slug(...);
        $find = Order::query()->where(...);

        return response()->json([$clean, $names, $slug, $find]);
    }

    public function authorized(Order $order)
    {
        $this->authorize(...);
        Gate::allows(...);
        $viaCallable = array_filter([$order], $this->check(...));

        return response()->json($viaCallable);
    }

    public function validated(CallableRequest $request, Order $order)
    {
        return response()->json(Order::mine()->get());
    }

    private function format($value)
    {
        return (string) $value;
    }

    private function check($value)
    {
        return true;
    }
}
