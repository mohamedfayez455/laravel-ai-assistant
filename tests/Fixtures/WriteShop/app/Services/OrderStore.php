<?php

declare(strict_types=1);

namespace Fixtures\WriteShop\Services;

use Fixtures\WriteShop\Models\Order;

class OrderStore
{
    public function delete(int $id): void
    {
        Order::destroy($id);
    }
}
