<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Http\Controllers;

use Fixtures\OwnershipShop\Models\Document;
use Fixtures\OwnershipShop\Models\Gadget;
use Fixtures\OwnershipShop\Models\Invoice;
use Fixtures\OwnershipShop\Models\Memo;
use Fixtures\OwnershipShop\Models\Note;
use Fixtures\OwnershipShop\Models\Order;
use Fixtures\OwnershipShop\Models\Shipment;
use Fixtures\OwnershipShop\Models\Tag;
use Fixtures\OwnershipShop\Models\Ticket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PolicyController
{
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json([]);
    }

    public function showViaGate(Order $order)
    {
        Gate::authorize('view', $order);

        return response()->json([]);
    }

    public function showViaCan(Request $request, Order $order)
    {
        abort_unless($request->user()->can('view', $order), 403);

        return response()->json([]);
    }

    public function showCannot(Request $request, Order $order)
    {
        if ($request->user()->cannot('view', $order)) {
            abort(403);
        }

        return response()->json([]);
    }

    public function showFind($id)
    {
        $order = Order::findOrFail($id);
        $this->authorize('view', $order);

        return response()->json($order);
    }

    public function index()
    {
        $this->authorize('viewAny', Order::class);

        return response()->json(Order::all());
    }

    public function classString(Order $order)
    {
        $this->authorize('view', Order::class);

        return response()->json([]);
    }

    public function inputModel(Request $request)
    {
        $order = Order::findOrFail($request->input('order_id'));
        $this->authorize('view', $order);

        return response()->json($order);
    }

    public function conditional(Request $request, Order $order)
    {
        if ($request->boolean('check')) {
            $this->authorize('view', $order);
        }

        return response()->json([]);
    }

    public function afterEarlyReturn(Request $request, Order $order)
    {
        if ($request->boolean('quick')) {
            return response()->json([]);
        }

        $this->authorize('view', $order);

        return response()->json([]);
    }

    public function reassigned(Order $order)
    {
        $order = $order->replicate();
        $this->authorize('view', $order);

        return response()->json([]);
    }

    public function otherModel($id, $itemId)
    {
        $order = Order::findOrFail($id);
        $this->authorize('view', $order);
        $tag = Tag::find($itemId);

        return response()->json([$order, $tag]);
    }

    public function updateOrder(Request $request, Order $order)
    {
        $this->authorize('update', $order);
        $order->update($request->only('status'));

        return response()->json([]);
    }

    public function writeThenAuthorize(Request $request, Order $order)
    {
        $order->update($request->only('status'));
        $this->authorize('update', $order);

        return response()->json([]);
    }

    public function invoiceShow(Invoice $invoice)
    {
        $this->authorize('view', $invoice);

        return response()->json([]);
    }

    public function ticketShow(Ticket $ticket)
    {
        $this->authorize('view', $ticket);

        return response()->json([]);
    }

    public function shipmentShow(Shipment $shipment)
    {
        $this->authorize('view', $shipment);

        return response()->json([]);
    }

    public function gadgetShow(Gadget $gadget)
    {
        $this->authorize('update-gadget', $gadget);

        return response()->json([]);
    }

    public function documentView(Document $document)
    {
        $this->authorize('view', $document);

        return response()->json([]);
    }

    public function documentUpdate(Document $document)
    {
        $this->authorize('update', $document);

        return response()->json([]);
    }

    public function noteShow(Note $note)
    {
        $this->authorize('view', $note);

        return response()->json([]);
    }

    public function memoShow(Memo $memo)
    {
        $this->authorize('view', $memo);

        return response()->json([]);
    }

    public function plain(Order $order)
    {
        return response()->json([]);
    }

    public function plainClassArg(Order $order)
    {
        return response()->json([]);
    }
}
