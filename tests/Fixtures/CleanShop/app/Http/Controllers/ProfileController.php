<?php

declare(strict_types=1);

namespace Fixtures\CleanShop\Http\Controllers;

// Ground truth: read, ownership-scoped (the caller's own profile).
class ProfileController extends Controller
{
    public function show()
    {
        return auth()->user();
    }
}
