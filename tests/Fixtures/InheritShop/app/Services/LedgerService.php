<?php

declare(strict_types=1);

namespace Fixtures\InheritShop\Services;

use Fixtures\InheritShop\Models\Order;

class LedgerService
{
    public function post(array $data): void
    {
        Order::create($data);
    }
}
