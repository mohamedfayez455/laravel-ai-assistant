<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

class NestedParentController extends BaseAuthController
{
    public function __construct()
    {
        if (config('x')) {
            parent::__construct();
        }
    }

    public function index()
    {
        return response()->json([]);
    }
}
