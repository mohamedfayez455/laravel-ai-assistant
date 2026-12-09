<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

class OverriddenCtorController extends BaseAuthController
{
    public function __construct() {}

    public function index()
    {
        return response()->json([]);
    }
}
