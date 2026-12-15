<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

use Fixtures\GatewayShop\Http\Requests\AddNoteRequest;
use Fixtures\GatewayShop\Http\Requests\BulkOrdersRequest;
use Fixtures\GatewayShop\Http\Requests\FeedbackRequest;
use Fixtures\GatewayShop\Http\Requests\StoreShopOrderRequest;
use Fixtures\GatewayShop\Http\Requests\UpdateShopOrderRequest;
use Fixtures\GatewayShop\Models\ShopOrder;
use Illuminate\Http\Request;

/**
 * Write routes of the GatewayShop fixture (routes/writes.php, only loaded by WriteGatewayTestCase).
 */
class ShopWriteController extends Controller
{
    // Create: authorized, owner-scoped, referenced by a fixture test (tests box satisfied).
    public function store(StoreShopOrderRequest $request)
    {
        $this->authorize('create', ShopOrder::class);

        $order = $request->user()->orders()->create($request->validated());

        return response()->json($order, 201);
    }

    // Update with ownership via policy; no test references it (needs a sign-off).
    public function update(UpdateShopOrderRequest $request, ShopOrder $order)
    {
        $this->authorize('update', $order);

        $order->update($request->validated());

        return response()->json($order);
    }

    // 422 path: the FormRequest rule rejects "invalid".
    public function addNote(AddNoteRequest $request, ShopOrder $order)
    {
        $this->authorize('update', $order);

        $order->update(['secret' => $request->validated()['note']]);

        return response()->json($order);
    }

    // Redirects back after writing: performed = unknown.
    public function archive(ShopOrder $order)
    {
        $this->authorize('update', $order);

        $order->update(['status' => 'archived']);

        return redirect()->back();
    }

    // Writes, then fails: 5xx, performed = unknown, never retried.
    public function boom(ShopOrder $order)
    {
        $this->authorize('update', $order);

        $order->update(['status' => 'boom']);

        throw new \RuntimeException('boom');
    }

    // A required array input the model cannot express: unbindable.
    public function bulk(BulkOrdersRequest $request)
    {
        $this->authorize('create', ShopOrder::class);

        $request->user()->orders()->create(['total' => count($request->validated()['items'])]);

        return response()->json(['ok' => true]);
    }

    // No authorization of any kind: never signable.
    public function feedback(FeedbackRequest $request)
    {
        $request->user()->orders()->create(['status' => 'feedback', 'secret' => $request->validated()['message']]);

        return response()->json(['ok' => true]);
    }

    // Route::match(['GET', 'POST']): a mixed-verb route is refused.
    public function mixed(Request $request)
    {
        $this->authorize('create', ShopOrder::class);

        $request->user()->orders()->create(['status' => 'mixed']);

        return response()->json(['ok' => true]);
    }
}
