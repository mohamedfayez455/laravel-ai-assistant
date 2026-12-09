<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Http\Controllers;

use Fixtures\OwnershipShop\Models\Aliased;
use Fixtures\OwnershipShop\Models\Approval;
use Fixtures\OwnershipShop\Models\Badge;
use Fixtures\OwnershipShop\Models\Contact;
use Fixtures\OwnershipShop\Models\Coupon;
use Fixtures\OwnershipShop\Models\Crate;
use Fixtures\OwnershipShop\Models\Deep;
use Fixtures\OwnershipShop\Models\Hack;
use Fixtures\OwnershipShop\Models\Mismatch;
use Fixtures\OwnershipShop\Models\Mismatch2;
use Fixtures\OwnershipShop\Models\Nest;
use Fixtures\OwnershipShop\Models\Order;
use Fixtures\OwnershipShop\Models\Parcel;
use Fixtures\OwnershipShop\Models\Project;
use Fixtures\OwnershipShop\Models\Quote;
use Fixtures\OwnershipShop\Models\Rebuilt;
use Fixtures\OwnershipShop\Models\Routed;
use Fixtures\OwnershipShop\Models\Skipper;
use Fixtures\OwnershipShop\Models\Stray;
use Fixtures\OwnershipShop\Models\Thing;
use Fixtures\OwnershipShop\Models\Token;
use Fixtures\OwnershipShop\Models\Trick;
use Fixtures\OwnershipShop\Models\Vault;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HardeningController
{
    public function couponShow(Coupon $coupon)
    {
        $this->authorize('view', $coupon);

        return response()->json([]);
    }

    public function badgeShow(Badge $badge)
    {
        $this->authorize('view', $badge);

        return response()->json([]);
    }

    public function tokenShow(Token $token)
    {
        $this->authorize('view', $token);

        return response()->json([]);
    }

    public function vaultShow(Vault $vault)
    {
        $this->authorize('view', $vault);

        return response()->json([]);
    }

    public function userVsTenant(Order $order)
    {
        $this->authorize('userVsTenant', $order);

        return response()->json([]);
    }

    public function userVsTeam(Order $order)
    {
        $this->authorize('userVsTeam', $order);

        return response()->json([]);
    }

    public function approverRel(Order $order)
    {
        $this->authorize('approverRel', $order);

        return response()->json([]);
    }

    public function teamRel(Order $order)
    {
        $this->authorize('teamRel', $order);

        return response()->json([]);
    }

    public function teamEq(Order $order)
    {
        $this->authorize('teamEq', $order);

        return response()->json([]);
    }

    public function aliasReassigned(Request $request, Order $order)
    {
        $user = $request->user();
        $user = $order->owner;
        abort_unless($user->can('view', $order), 403);

        return response()->json([]);
    }

    public function viaReq(Request $req, Order $order)
    {
        abort_unless($req->user()->can('view', $order), 403);

        return response()->json([]);
    }

    public function dbTable($id)
    {
        $order = Order::findOrFail($id);
        $this->authorize('view', $order);
        $other = DB::table('orders')->where('id', $id)->first();

        return response()->json([$order, $other]);
    }

    public function repoFind($id)
    {
        $order = Order::findOrFail($id);
        $this->authorize('view', $order);
        $other = $this->repo->find($id);

        return response()->json([$order, $other]);
    }

    public function serviceOther(Request $request, Order $order)
    {
        $this->authorize('view', $order);
        $other = app(OrderService::class)->run($order, $request->input('other_id'));

        return response()->json($other);
    }

    public function requestProp(Request $request, Order $order)
    {
        $this->authorize('view', $order);
        $other = $this->service->load($order, $request->other_id);

        return response()->json($other);
    }

    public function looseDeny(Request $request, Order $order)
    {
        if ($request->user()->cannot('view', $order)) {
            return response()->json(['count' => 404]);
        }

        return response()->json([]);
    }

    public function optOutNewQuery()
    {
        return response()->json([Project::all(), (new Project)->newModelQuery()->get()]);
    }

    public function rebuiltIndex()
    {
        return response()->json(Rebuilt::all());
    }

    public function skipperIndex()
    {
        return response()->json(Skipper::all());
    }

    public function aliasedIndex()
    {
        return response()->json(Aliased::all());
    }

    public function strayIndex()
    {
        return response()->json(Stray::all());
    }

    public function approvalIndex()
    {
        return response()->json(Approval::all());
    }

    public function mismatchIndex()
    {
        return response()->json(Mismatch::all());
    }

    public function mismatch2Index()
    {
        return response()->json(Mismatch2::all());
    }

    public function thingShow(Thing $thing)
    {
        return response()->json([]);
    }

    public function parcelShow(Parcel $parcel)
    {
        return response()->json([]);
    }

    public function crateShow(Crate $crate)
    {
        return response()->json([]);
    }

    public function hackShow(Hack $hack)
    {
        return response()->json([]);
    }

    public function trickShow(Trick $trick)
    {
        return response()->json([]);
    }

    public function nestShow(Nest $nest)
    {
        return response()->json([]);
    }

    public function deepShow(Deep $deep)
    {
        return response()->json([]);
    }

    public function routedShow(Routed $routed)
    {
        return response()->json([]);
    }

    public function projectGuest()
    {
        return response()->json(Project::all());
    }

    public function contactGuest(Contact $contact)
    {
        return response()->json([]);
    }

    public function quoteGuest(Quote $quote)
    {
        return response()->json([]);
    }
}
