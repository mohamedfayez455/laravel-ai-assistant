<?php

declare(strict_types=1);

// Fixture "existing test" for the destructive fixture: it calls ONE delete route by name, which is what discovery
// reads as test coverage for shop.addresses.destroy (and for nothing else). Never executed.

namespace Fixtures\GatewayShop\Tests;

final class ShopAddressesTest
{
    public function test_user_can_delete_their_address(): void
    {
        $this->actingAs($this->user())->deleteJson(route('shop.addresses.destroy', 1))->assertNoContent();
    }
}
