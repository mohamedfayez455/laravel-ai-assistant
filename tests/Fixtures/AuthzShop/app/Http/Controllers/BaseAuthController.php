<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

abstract class BaseAuthController
{
    public function __construct()
    {
        $this->middleware('auth');
    }
}
