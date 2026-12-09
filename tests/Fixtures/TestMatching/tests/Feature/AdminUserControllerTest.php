<?php

declare(strict_types=1);

namespace Fixtures\TestMatching\Tests\Feature;

// Mentions users and "home" in comments and strings only; the name
// AdminUserControllerTest merely contains the text "UserController".
final class AdminUserControllerTest
{
    public function test_something_unrelated(): void
    {
        // visit the home page, then log in and go home
        $label = 'home';
        $this->assertSame('home', $label);
    }
}
