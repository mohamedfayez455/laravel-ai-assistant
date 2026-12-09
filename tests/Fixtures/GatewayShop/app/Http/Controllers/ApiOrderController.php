<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

use Illuminate\Http\Request;

class ApiOrderController extends Controller
{
    // Read behind a token (RequestGuard / viaRequest) guard.
    public function index(Request $request)
    {
        return $request->user()->orders()->get();
    }
}
