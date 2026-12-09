<?php

declare(strict_types=1);

namespace Fixtures\InheritShop\Services;

use Fixtures\InheritShop\Models\Order;

class InvoiceService
{
    public function issue(array $data): void
    {
        Order::create($data);
    }
}
