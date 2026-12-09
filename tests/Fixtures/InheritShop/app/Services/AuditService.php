<?php

declare(strict_types=1);

namespace Fixtures\InheritShop\Services;

use Fixtures\InheritShop\Models\Order;

class AuditService
{
    public function record(array $data): void
    {
        Order::create($data);
    }
}
