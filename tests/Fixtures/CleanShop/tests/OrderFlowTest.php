<?php

declare(strict_types=1);

// Fixture "existing test" — its mere presence/references are a coverage signal
// for the discovery engine. It is never executed by the package test suite.

namespace Fixtures\CleanShop\Tests;

final class OrderFlowTest
{
    public function test_user_can_cancel_their_own_order(): void
    {
        // references OrderController and OrderService behaviour
    }

    public function test_user_cannot_cancel_another_users_order(): void {}
}
