<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

class AdminOrderController extends Controller
{
    // Read behind the custom `admin` session guard.
    public function index()
    {
        return auth('admin')->user()->orders()->get();
    }
}
