<?php

declare(strict_types=1);

namespace Fixtures\AdapterShop\Http\Controllers;

use Acme\Kit\Http\BaseController;
use Fixtures\AdapterShop\Models\Account;
use Fixtures\AdapterShop\Models\Card;
use Fixtures\AdapterShop\Repositories\CardsRepository;
use Illuminate\Http\Request;

class CardsController extends BaseController
{
    public const REPOSITORY_NAME = CardsRepository::NAME;

    // ---------------------------------------------------------------- positives

    /** Owner column + companion via the repository (untyped property resolved from the constant). */
    public function ownedIndex()
    {
        return $this->success($this->repository->ownedList());
    }

    /** Declared check reached through a repository wrapper. */
    public function show($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! $this->repository->checkCardOwnedByUser($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    public function showDirect($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** Auto-detected check helper (identity equality), no config needed. */
    public function showAuto($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! owns_card($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    public function showAbort($id)
    {
        $card = $this->repository->getModel($id);

        abort_unless(check_model_owned_by_user($card, user()), 404);

        return $this->success($card);
    }

    public function showAlias($id)
    {
        $account = user();
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, $account)) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** A write that is gated: ownership is proven, the rest of the write gates still apply. */
    public function update(Request $request, $id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        return $this->success($this->repository->update($card, $request->only(['name'])));
    }

    /** The repository method loads the model and enforces ownership (throws), returning the model. */
    public function showViaRepo($id)
    {
        return $this->success($this->repository->findOwned($id));
    }

    /** Two hops: controller -> repository -> OwnedRows (needs delegation_depth >= 2). */
    public function deepIndex()
    {
        return $this->success($this->repository->viaRows());
    }

    // -------------------------------------------------------------------- traps

    /** Missing `!`: denies the owners and lets strangers through. */
    public function showInverted($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || $this->repository->checkCardOwnedByUser($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    public function showInvertedDirect($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** The "user" is looked up from request input, not the caller. */
    public function showRequestUser(Request $request, $id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, Account::find($request->get('user_id')))) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** `request_user()` is a lookup by request input: not an auth helper. */
    public function showRequestHelper($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, request_user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** `fetch_account()` has a fallback expression: not a plain auth lookup. */
    public function showFetched($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, fetch_account())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** The gate is not at the top level of the action. */
    public function showNested(Request $request, $id)
    {
        $card = $this->repository->getModel($id);

        if ($request->has('check')) {
            if (! $card || ! check_model_owned_by_user($card, user())) {
                return $this->notFound();
            }
        }

        return $this->success($card);
    }

    /** The block does not deny anything. */
    public function showNoDeny($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            $note = 'not yours';
        }

        return $this->success($card);
    }

    /** `missing()` answers 200 — not a denial. */
    public function showFakeDeny($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->missing();
        }

        return $this->success($card);
    }

    /** The model is loaded again by the same id after the gate. */
    public function showReload($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        return $this->success($this->repository->getModel($id));
    }

    /** `&&`: only denies when the model is missing AND not owned — a stranger passes. */
    public function showAndChain($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card && ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** The checked model is never used afterwards. */
    public function showUnused($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        return $this->success([]);
    }

    /** The checked variable is reassigned after the gate. */
    public function showReassigned($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        $card = $this->repository->getModel($id + 1);

        return $this->success($card);
    }

    /** `||` in the helper body: auto-detection must refuse it. */
    public function showOrHelper($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! owns_card_or_admin($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** `!==` in the helper body: auto-detection must refuse it. */
    public function showNotEqualHelper($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! differs_from_owner($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** The callee's `return null` does not stop this action. */
    public function showViaRepoNull($id)
    {
        return $this->success($this->repository->findOwnedOrNull($id));
    }

    /** The callee enforces ownership of a record but hands back a flag, not the record. */
    public function showViaRepoFlag($id)
    {
        $this->repository->assertOwned($id);

        return $this->success($this->repository->getModel($id));
    }

    /** The enforcing call only runs for some requests. */
    public function showViaRepoConditional(Request $request, $id)
    {
        if ($request->boolean('strict')) {
            $this->repository->findOwned($id);
        }

        return $this->success($this->repository->getModel($id));
    }

    // ------------------------------------------------ review round: gate hardening

    /** An early return before the gate. */
    public function showEarlyReturn(Request $request, $id)
    {
        $card = $this->repository->getModel($id);

        if ($request->has('raw')) {
            return $this->success($card);
        }

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** The model is already used (and destroyed) before it is checked. */
    public function showDeleteBeforeGate($id)
    {
        $card = $this->repository->getModel($id);
        $this->repository->delete($card);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    public function showGoto($id)
    {
        $card = $this->repository->getModel($id);
        goto check;

        check:
        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** The denial helper has a non-denying path. */
    public function showQuietDeny($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->quietDeny();
        }

        return $this->success($card);
    }

    /** The denial response embeds the gated model. */
    public function showDenyEmbeds($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return response()->json($card, 404);
        }

        return $this->success($card);
    }

    /** A read that only acts on the checked model and returns something else. */
    public function showTouchOnly($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        $this->repository->delete($card);

        return $this->success(['ok' => true]);
    }

    /** Another record is loaded after the gate. */
    public function showOtherLoad($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        return $this->success([$card, Card::find(5)]);
    }

    /** The caller alias is rebound by a foreach. */
    public function showAliasForeach(Request $request, $id)
    {
        $account = user();
        foreach ($request->get('accounts') as $account) {
            $seen = $account;
        }
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, $account)) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** The caller alias is rebound by destructuring. */
    public function showAliasList(Request $request, $id)
    {
        $account = user();
        [$account] = $request->get('accounts');
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, $account)) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** Loose `==` helper. */
    public function showLooseHelper($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! owns_card_loose($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** Identical to showDirect, but registered on a route with no authentication. */
    public function showDirectGuest($id)
    {
        $card = $this->repository->getModel($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return $this->notFound();
        }

        return $this->success($card);
    }

    /** Identical to ownedIndex, but on a route with no authentication. */
    public function ownedIndexGuest()
    {
        return $this->success($this->repository->ownedListGuest());
    }

    public function argCompanionIndex()
    {
        return $this->success($this->repository->ownedListArgCompanion());
    }

    // ---------------------------------------------------- owner-column traps

    public function noCompanionIndex()
    {
        return $this->success($this->repository->ownedListNoCompanion());
    }

    public function literalCompanionIndex()
    {
        return $this->success($this->repository->ownedListLiteralCompanion());
    }

    public function requestOwnerIndex(Request $request)
    {
        return $this->success($this->repository->ownedListByRequest($request));
    }

    public function whenAskedIndex(Request $request)
    {
        return $this->success($this->repository->ownedListWhenAsked($request->all()));
    }

    public function earlyReturnIndex(Request $request)
    {
        return $this->success($this->repository->ownedListEarlyReturn($request->all()));
    }

    public function fetchedAccountIndex()
    {
        return $this->success($this->repository->ownedListByFetchedAccount());
    }
}
