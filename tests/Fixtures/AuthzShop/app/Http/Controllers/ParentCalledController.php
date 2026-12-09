<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

class ParentCalledController extends BaseAuthController
{
    public function __construct()
    {
        parent::__construct();
    }

    public function index()
    {
        return response()->json([]);
    }
}
