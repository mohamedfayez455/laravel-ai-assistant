<?php

declare(strict_types=1);

namespace Fixtures\AdapterShop\Repositories;

use Fixtures\AdapterShop\Models\Card;

class OwnedRows
{
    public function scoped()
    {
        return Card::query()->where('customer.id', user()->getAccountId())->where('customer.userType', user()->getAccountType())->get();
    }
}
