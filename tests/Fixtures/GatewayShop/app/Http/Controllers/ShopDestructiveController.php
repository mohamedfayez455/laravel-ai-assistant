<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

use Fixtures\GatewayShop\Models\Address;
use Fixtures\GatewayShop\Models\Attachment;
use Fixtures\GatewayShop\Models\Comment;
use Fixtures\GatewayShop\Models\Coupon;
use Fixtures\GatewayShop\Models\Invoice;
use Fixtures\GatewayShop\Models\Note;
use Fixtures\GatewayShop\Models\Shredder;
use Fixtures\GatewayShop\Models\UserAddress;
use Fixtures\GatewayShop\Support\AddressArchiver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Destructive routes of the GatewayShop fixture (routes/destructive.php, only loaded by DestructiveGatewayTestCase).
 * Each action is one shape the soft-delete analysis must judge.
 */
class ShopDestructiveController extends Controller
{
    public function __construct(private AddressArchiver $addresses) {}

    // Provable soft delete: policy-authorized, `delete()` on the route-bound model, referenced by a fixture test.
    public function destroyAddress(Address $address)
    {
        $this->authorize('delete', $address);

        $address->delete();

        return response()->noContent();
    }

    // A camelCase action parameter behind a snake_case placeholder: the payload is keyed by `user_address`.
    public function destroyUserAddress(UserAddress $userAddress)
    {
        $this->authorize('delete', $userAddress);

        $userAddress->delete();

        return response()->noContent();
    }

    // Soft delete through an abstract parent model; no test references it (a sign-off replaces the tests box).
    public function destroyNote(Note $note)
    {
        $this->authorize('delete', $note);

        $note->delete();

        return response()->noContent();
    }

    // A model without SoftDeletes: a hard delete.
    public function destroyCoupon(Coupon $coupon)
    {
        $this->authorize('delete', $coupon);

        $coupon->delete();

        return response()->noContent();
    }

    // forceDelete(): hard.
    public function purgeAddress(Address $address)
    {
        $this->authorize('delete', $address);

        $address->forceDelete();

        return response()->noContent();
    }

    // Bulk: delete() on a query builder.
    public function destroyAddresses(Request $request)
    {
        Address::where('user_id', $request->user()->id)->delete();

        return response()->noContent();
    }

    // Bulk: destroy() by id list.
    public function destroyManyAddresses(Request $request)
    {
        Address::destroy((array) $request->input('ids'));

        return response()->noContent();
    }

    // Hard: a raw query-builder delete.
    public function destroyRawAddress(Request $request, int $id)
    {
        DB::table('addresses')->where('id', $id)->where('user_id', $request->user()->id)->delete();

        return response()->noContent();
    }

    // SoftDeletes, but the model overrides delete().
    public function destroyInvoice(Invoice $invoice)
    {
        $this->authorize('delete', $invoice);

        $invoice->delete();

        return response()->noContent();
    }

    // Delegated: the delete happens in a service.
    public function archiveViaService(Address $address)
    {
        $this->authorize('delete', $address);

        $this->addresses->archive($address);

        return response()->noContent();
    }

    // SoftDeletes, plus a deleting hook that deletes the replies (a cascade note).
    public function destroyComment(Comment $comment)
    {
        $this->authorize('delete', $comment);

        $comment->delete();

        return response()->noContent();
    }

    // SoftDeletes, plus a deleting hook that force-deletes the children (hard).
    public function destroyAttachment(Attachment $attachment)
    {
        $this->authorize('delete', $attachment);

        $attachment->delete();

        return response()->noContent();
    }

    // Statically a soft delete (the same as destroyAddress). A test-only deleting hook can hard-delete at runtime.
    public function destroySneakyAddress(Address $address)
    {
        $this->authorize('delete', $address);

        $address->delete();

        return response()->noContent();
    }

    // A soft delete behind a route that also answers POST: refused (DELETE only).
    public function destroyMixedNote(Note $note)
    {
        $this->authorize('delete', $note);

        $note->delete();

        return response()->noContent();
    }

    // A soft delete behind POST ("archive"): refused (DELETE only).
    public function archiveAddress(Address $address)
    {
        $this->authorize('delete', $address);

        $address->delete();

        return response()->noContent();
    }

    // Restore is an ordinary write (kind = write), not a destructive operation.
    public function restoreAddress(Request $request, int $address)
    {
        $record = Address::withTrashed()->where('user_id', $request->user()->id)->findOrFail($address);

        $this->authorize('restore', $record);

        $record->restore();

        return response()->json(['restored' => true]);
    }

    // Statically a soft delete; at runtime the model forces hard deletes through a constant the static walk cannot read
    // (what the runtime probe is for).
    public function destroyShredder(Shredder $shredder)
    {
        $this->authorize('delete', $shredder);

        $shredder->delete();

        return response()->noContent();
    }

    // Bulk: delete() inside a loop.
    public function destroyEach(Request $request)
    {
        foreach (Address::where('user_id', $request->user()->id)->get() as $address) {
            $address->delete();
        }

        return response()->noContent();
    }

    // Bulk: more than one delete() call.
    public function destroyBoth(Address $address, Note $note)
    {
        $this->authorize('delete', $address);

        $address->delete();
        $note->delete();

        return response()->noContent();
    }

    // Hard: truncate().
    public function truncateAddresses()
    {
        Address::truncate();

        return response()->noContent();
    }

    // Unknown: the deleted model is not an action parameter.
    public function destroyLocal(Request $request, int $id)
    {
        $address = Address::where('user_id', $request->user()->id)->findOrFail($id);

        $address->delete();

        return response()->noContent();
    }

    // Unknown: the parameter is reassigned before delete().
    public function destroyReassigned(Address $address)
    {
        $this->authorize('delete', $address);

        $address = $address->fresh();
        $address->delete();

        return response()->noContent();
    }

    // Unknown: the parameter has no type.
    public function destroyUntyped($address)
    {
        $address->delete();

        return response()->noContent();
    }

    // Unknown: the route has no {address} placeholder.
    public function destroyUnbound(Address $address)
    {
        $this->authorize('delete', $address);

        $address->delete();

        return response()->noContent();
    }

    // Unknown: deleteQuietly() skips model events (Laravel 9+; never executed by the fixture tests).
    public function destroyQuietly(Address $address)
    {
        $this->authorize('delete', $address);

        $address->deleteQuietly();

        return response()->noContent();
    }

    // Unknown: deleteOrFail() is not the plain delete() that can be proven.
    public function destroyOrFail(Address $address)
    {
        $this->authorize('delete', $address);

        $address->deleteOrFail();

        return response()->noContent();
    }

    // Hard: forceDeleteQuietly() (Laravel 9+; never executed by the fixture tests).
    public function purgeQuietly(Address $address)
    {
        $this->authorize('delete', $address);

        $address->forceDeleteQuietly();

        return response()->noContent();
    }
}
