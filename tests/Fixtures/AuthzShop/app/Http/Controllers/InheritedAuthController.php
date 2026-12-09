<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

class InheritedAuthController extends BaseAuthController
{
    public function index()
    {
        return response()->json([]);
    }
}
