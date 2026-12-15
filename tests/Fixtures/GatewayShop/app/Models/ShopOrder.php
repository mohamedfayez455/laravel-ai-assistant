<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Models;

/**
 * The write fixture's view of an order (same table). A separate class so its policy lives in its own file
 * and the existing OrderPolicy (whose hash the recorded example trace carries) stays untouched.
 */
class ShopOrder extends Order
{
    protected $table = 'orders';
}
