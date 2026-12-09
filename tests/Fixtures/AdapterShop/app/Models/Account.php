<?php

declare(strict_types=1);

namespace Fixtures\AdapterShop\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class Account extends Authenticatable
{
    public function getAccountId()
    {
        return $this->id;
    }

    public function getAccountType(): string
    {
        return 'customer';
    }
}
