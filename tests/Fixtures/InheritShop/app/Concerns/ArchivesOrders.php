<?php

declare(strict_types=1);

namespace Fixtures\InheritShop\Concerns;

use Fixtures\InheritShop\Models\Order;

trait ArchivesOrders
{
    public function archive(Order $order)
    {
        $this->authorize('archive', $order);

        $order->update(['archived' => true]);
    }
}
