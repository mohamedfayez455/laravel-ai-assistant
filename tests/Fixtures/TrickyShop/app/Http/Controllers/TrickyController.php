<?php

declare(strict_types=1);

namespace Fixtures\TrickyShop\Http\Controllers;

use Fixtures\TrickyShop\Models\Order;
use Fixtures\TrickyShop\Models\User;
use Fixtures\TrickyShop\Support\GateKeeper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Every method here is a trap for a naive analyzer. The engine must NOT claim
 * ownership or authorization for any of them.
 */
class TrickyController
{
    // Negated scope is the INVERSE of ownership — must not count as ownership.
    public function negatedWhere()
    {
        return Order::where('user_id', '!=', auth()->id())->get();
    }

    // delete() on the auth user is a destructive write, NOT ownership scoping.
    public function userDelete()
    {
        auth()->user()->delete();

        return response()->noContent();
    }

    // A `can()` on the WRONG receiver and a "Gate"-named class are not authorization.
    public function fakeAuthz($id)
    {
        Cache::get('x'); // noise
        GateKeeper::check();

        return Order::find($id);
    }

    // push() on a collection is not a database write — must stay a clean read.
    public function collectionPush()
    {
        $items = collect([1, 2]);
        $items->push(3);

        return $items;
    }

    // $user loaded by arbitrary id is a potential IDOR — accessing its relation
    // must NOT be credited as ownership.
    public function loadUserById($id)
    {
        $user = User::find($id);

        return $user->orders()->get();
    }

    // A Policy class exists for Order, but it is never invoked here.
    public function policyButNoCall($id)
    {
        return Order::find($id);
    }

    // Cache/Storage/request/collection calls that share names with Eloquent writes.
    public function cacheForget()
    {
        Cache::forget('k');

        return response()->noContent();
    }

    public function cacheHelperForget()
    {
        cache()->forget('k');

        return response()->noContent();
    }

    public function storageDelete()
    {
        Storage::delete('a.txt');
        Storage::disk('s3')->delete('b.txt');

        return response()->noContent();
    }

    public function requestMerge(Request $request)
    {
        $request->merge(['a' => 1]);
        $request->update(['b' => 2]);

        return response()->noContent();
    }

    public function collectPush()
    {
        collect([1])->push(2);

        return response()->noContent();
    }

    // Typed model parameter: delete() is a real destructive write.
    public function typedDelete(Order $order)
    {
        $order->delete();

        return response()->noContent();
    }

    public function queryUpdate($id)
    {
        Order::where('id', $id)->update(['status' => 'x']);

        return response()->noContent();
    }

    public function dbTableInsert()
    {
        DB::table('x')->insert(['a' => 1]);

        return response()->noContent();
    }

    // Receiver type cannot be inferred: only a weak note, never a strong write.
    public function untypedSave($thing)
    {
        $thing->save();

        return response()->noContent();
    }
}
