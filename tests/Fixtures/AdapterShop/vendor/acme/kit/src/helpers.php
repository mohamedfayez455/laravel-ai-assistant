<?php

declare(strict_types=1);
use Fixtures\AdapterShop\Models\Account;

if (! function_exists('user')) {
    /**
     * Current user (a plain auth lookup: auto-detected as an auth helper).
     */
    function user($guard = null)
    {
        return auth($guard)->user();
    }
}

if (! function_exists('fetch_account')) {
    /**
     * NOT a plain lookup (a fallback expression): must not be auto-detected.
     */
    function fetch_account()
    {
        return auth()->user() ?? abort(401);
    }
}

if (! function_exists('request_user')) {
    /**
     * Looks a user up by request input: never the caller.
     */
    function request_user()
    {
        return Account::find(request('user_id'));
    }
}
