<?php

declare(strict_types=1);

// Fixture "existing test" for the write fixture: it calls ONE write route by name, which is what
// discovery reads as test coverage for shop.orders.store (and for nothing else). Never executed.

namespace Fixtures\GatewayShop\Tests;

final class ShopOrdersTest
{
    public function test_user_can_create_an_order(): void
    {
        $this->actingAs($this->user())->postJson(route('shop.orders.store'), ['total' => 10])->assertCreated();
    }
}
