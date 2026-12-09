<?php

declare(strict_types=1);

namespace Fixtures\ScopeShop\Http\Controllers;

use Fixtures\ScopeShop\Models\Order;
use Fixtures\ScopeShop\Services\ChainService;
use Fixtures\ScopeShop\Services\OrderService;
use Illuminate\Http\Request;

class ScopeController
{
    private OrderService $svc;

    private ChainService $chain;

    // ---------------------------------------------------------------- positives

    public function ownIndex()
    {
        return Order::where('user_id', auth()->id())->get();
    }

    public function relIndex()
    {
        return auth()->user()->orders()->get();
    }

    public function varIndex()
    {
        $q = Order::where('user_id', auth()->id());

        return response()->json($q->get());
    }

    public function writeOwn($id)
    {
        Order::where('user_id', auth()->id())->where('id', $id)->delete();

        return response()->json([]);
    }

    public function serviceRows()
    {
        return response()->json($this->svc->ownedRows());
    }

    public function depth3Rows()
    {
        return response()->json($this->chain->rows());
    }

    /** Same query as ownIndex, but registered on a route with no authentication. */
    public function guestOwn()
    {
        return Order::where('user_id', auth()->id())->get();
    }

    // ---------------------------------------------------- C1: loose value check

    public function reqDefault(Request $request)
    {
        return Order::where('user_id', $request->input('user_id', auth()->id()))->get();
    }

    public function reqElvis(Request $request)
    {
        return Order::where('user_id', $request->user_id ?: auth()->id())->get();
    }

    public function managerAttr()
    {
        return Order::where('user_id', auth()->user()->manager_id)->get();
    }

    public function deepOwnerAttr()
    {
        return Order::where('user_id', auth()->user()->company->owner_id)->get();
    }

    // --------------------------------------------- C2: arbitrary user method

    public function userFind($id)
    {
        return auth()->user()->find($id);
    }

    public function userNewQuery($id)
    {
        return auth()->user()->newQuery()->where('id', $id)->first();
    }

    public function userGetKey($id)
    {
        $key = auth()->user()->getKey();

        return Order::find($id);
    }

    public function userNullsafe()
    {
        return auth()->user()?->orders()->get();
    }

    public function reqLikeVariable(Request $req)
    {
        return $req->user()->orders()->get();
    }

    // ------------------------------------------- C3: not tied to the output

    public function conditionalScope(Request $request, $id)
    {
        if ($request->has('mine')) {
            $q = Order::where('user_id', auth()->id());

            return response()->json($q->get());
        }

        return Order::find($id);
    }

    public function countThenFind($id)
    {
        $n = Order::where('user_id', auth()->id())->count();

        return Order::find($id);
    }

    public function existsThenFind($id)
    {
        if (! Order::where('user_id', auth()->id())->exists()) {
            abort(404);
        }

        return Order::find($id);
    }

    public function orWhereWidened()
    {
        return Order::where('user_id', auth()->id())->orWhere('public', 1)->get();
    }

    public function withoutScopes()
    {
        return Order::where('user_id', auth()->id())->withoutGlobalScopes()->get();
    }

    public function discardedQuery($id)
    {
        Order::where('user_id', auth()->id())->get();

        return Order::find($id);
    }

    public function scopedVariableUnused($id)
    {
        $q = Order::where('user_id', auth()->id());

        return Order::find($id);
    }

    public function belongsToManager()
    {
        return Order::whereBelongsTo(auth()->user(), 'manager')->get();
    }

    public function serviceCountOnly($id)
    {
        $this->svc->countMine();

        return Order::find($id);
    }

    public function serviceDiscarded($id)
    {
        $this->svc->ownedRowsUsed();

        return Order::find($id);
    }

    public function serviceConditional(Request $request)
    {
        if ($request->has('mine')) {
            return response()->json($this->svc->ownedRowsConditional());
        }

        return response()->json(Order::all());
    }

    public function depth3CountOnly($id)
    {
        $this->chain->countOnly();

        return Order::find($id);
    }

    // ------------------------------------------------ C5: earlier loops / jumps

    public function afterForeachReturn(Request $request)
    {
        foreach ([1, 2] as $i) {
            if ($request->has('x')) {
                return response()->json([]);
            }
        }

        return Order::where('user_id', auth()->id())->get();
    }

    public function afterSwitchReturn(Request $request)
    {
        switch ($request->get('kind')) {
            case 'a':
                return response()->json([]);
        }

        return Order::where('user_id', auth()->id())->get();
    }

    public function afterTryReturn(Request $request)
    {
        try {
            if ($request->has('x')) {
                return response()->json([]);
            }
        } catch (\Throwable $e) {
        }

        return Order::where('user_id', auth()->id())->get();
    }

    // -------------------------------- W1: configured flat column + companion

    public function kindMissing()
    {
        return Order::where('user_id', auth()->id())->get();
    }

    public function kindPresent()
    {
        return Order::where('user_id', auth()->id())->where('kind', auth()->user()->kind)->get();
    }
}
