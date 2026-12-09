<?php

declare(strict_types=1);

// Fixture "existing test" — it calls the CleanShop routes, which is what the
// discovery engine reads as test coverage. It is never executed by the package
// test suite.

namespace Fixtures\CleanShop\Tests;

final class OrderFlowTest
{
    public function test_user_can_place_an_order(): void
    {
        $this->actingAs($this->user())->postJson(route('api.orders.store'), ['sku' => 'abc'])->assertCreated();
    }

    public function test_user_can_cancel_their_own_order(): void
    {
        $order = $this->orderFor($this->user());

        $this->actingAs($this->user())->postJson('/api/orders/'.$order->id.'/cancel')->assertOk();
    }

    public function test_user_cannot_cancel_another_users_order(): void
    {
        $order = $this->orderFor($this->otherUser());

        $this->actingAs($this->user())->postJson("/api/orders/{$order->id}/cancel")->assertForbidden();
    }
}
