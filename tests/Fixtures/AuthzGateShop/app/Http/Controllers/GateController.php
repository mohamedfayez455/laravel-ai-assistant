<?php

declare(strict_types=1);

namespace Fixtures\AuthzGateShop\Http\Controllers;

use Fixtures\AuthzGateShop\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class GateController
{
    // ---------------------------------------------------------------- enforced

    public function authorizeTop(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json($order);
    }

    public function gateAllowsAbort()
    {
        if (! Gate::allows('manage')) {
            abort(403);
        }

        return response()->json([]);
    }

    public function gateDeniesAbort()
    {
        if (Gate::denies('manage')) {
            abort(403);
        }

        return response()->json([]);
    }

    public function canAbortUnless()
    {
        abort_unless(auth()->user()->can('manage'), 403);

        return response()->json([]);
    }

    public function cannotAbortIf()
    {
        abort_if(auth()->user()->cannot('manage'), 403);

        return response()->json([]);
    }

    // -------------------------------------------------------------------- traps

    public function discardedCan()
    {
        $ok = auth()->user()->can('manage');

        return response()->json([]);
    }

    public function nonDenyingIf()
    {
        if (auth()->user()->can('manage')) {
            $n = 1;
        }

        return response()->json([]);
    }

    public function conditionalAuthorize(Request $request, Order $order)
    {
        if ($request->has('strict')) {
            $this->authorize('view', $order);
        }

        return response()->json($order);
    }

    public function invertedAllows()
    {
        if (Gate::allows('manage')) {
            abort(403);
        }

        return response()->json([]);
    }

    public function invertedDenies()
    {
        if (! Gate::denies('manage')) {
            abort(403);
        }

        return response()->json([]);
    }

    public function invertedAbortIf()
    {
        abort_if(auth()->user()->can('manage'), 403);

        return response()->json([]);
    }

    public function andBypass(Request $request)
    {
        if (! Gate::allows('manage') && $request->has('x')) {
            abort(403);
        }

        return response()->json([]);
    }

    public function earlyReturnBefore(Request $request)
    {
        if ($request->has('x')) {
            return response()->json([]);
        }

        $this->authorize('manage');

        return response()->json([]);
    }
}
