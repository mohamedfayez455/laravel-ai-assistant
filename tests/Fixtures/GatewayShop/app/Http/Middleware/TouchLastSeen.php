<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Middleware;

use Closure;
use Fixtures\GatewayShop\Models\User;
use Illuminate\Http\Request;

/** Bookkeeping write on every authenticated request: outside the action, never a conflict. */
class TouchLastSeen
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if ($user !== null) {
            User::query()->whereKey($user->getKey())->update(['last_seen_at' => now()]);
        }

        return $next($request);
    }
}
