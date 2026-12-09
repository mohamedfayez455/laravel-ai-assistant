<?php

declare(strict_types=1);

namespace Fixtures\AdapterShop\Repositories;

use Fixtures\AdapterShop\Models\Account;
use Fixtures\AdapterShop\Models\Card;
use Illuminate\Http\Request;

class CardsRepository
{
    public const NAME = 'cards';

    private OwnedRows $rows;

    public function getModel($id)
    {
        return Card::find($id);
    }

    /** Loads the model AND enforces ownership, ending the request with an exception otherwise. */
    public function findOwned($id)
    {
        $card = Card::find($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            throw new \RuntimeException('Card not found');
        }

        return $card;
    }

    /** A `return` here only leaves this method; the caller carries on. */
    public function findOwnedOrNull($id)
    {
        $card = Card::find($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            return null;
        }

        return $card;
    }

    /** Enforces ownership of a record, but returns a flag rather than the record. */
    public function assertOwned($id)
    {
        $card = Card::find($id);

        if (! $card || ! check_model_owned_by_user($card, user())) {
            throw new \RuntimeException('Card not found');
        }

        return true;
    }

    public function list()
    {
        return Card::query()->get();
    }

    public function create(array $data)
    {
        return Card::create($data);
    }

    public function update(Card $card, array $data)
    {
        $card->update($data);

        return $card;
    }

    public function delete(Card $card)
    {
        $card->delete();
    }

    /** A thin wrapper around the declared owner-check helper. */
    public function checkCardOwnedByUser(Card $card, Account $user): bool
    {
        return check_model_owned_by_user($card, $user);
    }

    /** Dotted owner column + companion, both from the caller (through a `$user = user()` alias). */
    public function ownedList()
    {
        $user = user();

        return Card::query()->where('customer.id', $user->getAccountId())->where('customer.userType', $user->getAccountType())->get();
    }

    public function ownedListGuest()
    {
        $user = user();

        return Card::query()->where('customer.id', $user->getAccountId())->where('customer.userType', $user->getAccountType())->get();
    }

    /** The owner column without its required companion. */
    public function ownedListNoCompanion()
    {
        return Card::query()->where('customer.id', user()->getAccountId())->get();
    }

    /** The companion compares against a literal, not a value from the caller. */
    public function ownedListLiteralCompanion()
    {
        return Card::query()->where('customer.id', user()->getAccountId())->where('customer.userType', 'customer')->get();
    }

    /** The owner id comes from request input, not from the caller. */
    public function ownedListByRequest(Request $request)
    {
        return Card::query()->where('customer.id', $request->get('customer'))->where('customer.userType', user()->getAccountType())->get();
    }

    /** The owner filter only runs for some callers/options. */
    public function ownedListWhenAsked(array $options)
    {
        $query = Card::query();

        if (! empty($options['mine'])) {
            $query->where('customer.id', user()->getAccountId())->where('customer.userType', user()->getAccountType());
        }

        return $query->get();
    }

    /** The filter is skipped by an early return. */
    public function ownedListEarlyReturn(array $options)
    {
        if (empty($options['mine'])) {
            return Card::query()->get();
        }

        return Card::query()->where('customer.id', user()->getAccountId())->where('customer.userType', user()->getAccountType())->get();
    }

    /** The companion getter is called with an argument: not "derived from the caller". */
    public function ownedListArgCompanion()
    {
        return Card::query()->where('customer.id', user()->getAccountId())->where('customer.userType', user()->getAccountType('x'))->get();
    }

    /** A helper whose body is not a plain auth lookup. */
    public function ownedListByFetchedAccount()
    {
        return Card::query()->where('customer.id', fetch_account()->getAccountId())->where('customer.userType', fetch_account()->getAccountType())->get();
    }

    /** Owner scoping two hops away (repository -> OwnedRows). */
    public function viaRows()
    {
        return $this->rows->scoped();
    }
}
