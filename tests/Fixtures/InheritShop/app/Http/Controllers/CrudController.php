<?php

declare(strict_types=1);

namespace Fixtures\InheritShop\Http\Controllers;

use Fixtures\InheritShop\Models\Order;
use Illuminate\Http\Request;

abstract class CrudController
{
    public function destroy(Order $order)
    {
        $this->authorize('delete', $order);

        $order->delete();
    }

    public function update(Request $request, Order $order)
    {
        $this->authorize('update', $order);

        $order->update($request->all());
    }
}
