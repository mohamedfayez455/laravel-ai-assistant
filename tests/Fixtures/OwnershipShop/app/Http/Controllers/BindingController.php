<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Http\Controllers;

use Fixtures\OwnershipShop\Models\Contact;
use Fixtures\OwnershipShop\Models\Quote;
use Fixtures\OwnershipShop\Models\Receipt;
use Fixtures\OwnershipShop\Models\Voucher;
use Fixtures\OwnershipShop\Models\Wrong;

class BindingController
{
    public function contactShow(Contact $contact)
    {
        return response()->json([]);
    }

    public function voucherShow(Voucher $voucher)
    {
        return response()->json([]);
    }

    public function quoteShow(Quote $quote)
    {
        return response()->json([]);
    }

    public function receiptShow(Receipt $receipt)
    {
        return response()->json([]);
    }

    public function wrongShow(Wrong $wrong)
    {
        return response()->json([]);
    }
}
