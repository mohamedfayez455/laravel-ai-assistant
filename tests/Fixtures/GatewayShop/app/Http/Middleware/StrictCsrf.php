<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;

/**
 * The framework's CSRF middleware that does NOT skip itself while "running unit tests", so a test can prove
 * that the package's write sub-request really passes CSRF (and that a request without a token does not).
 * Extends VerifyCsrfToken, which exists (as the base or as a deprecated alias) in every supported Laravel.
 */
class StrictCsrf extends VerifyCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}
