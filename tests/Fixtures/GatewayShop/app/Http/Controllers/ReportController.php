<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

class ReportController extends Controller
{
    // Read behind `throttle:2,1`.
    public function summary()
    {
        return auth()->user()->orders()->get();
    }
}
