<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

class PlainController
{
    public function index()
    {
        return response()->json([]);
    }
}
