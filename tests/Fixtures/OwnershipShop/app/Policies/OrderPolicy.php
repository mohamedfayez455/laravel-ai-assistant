<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Policies;

use Fixtures\OwnershipShop\Models\Order;
use Fixtures\OwnershipShop\Models\User;
use Illuminate\Auth\Access\Response;

class OrderPolicy
{
    // ---- real ownership ----
    public function view(User $user, Order $order): bool
    {
        return $user->id === $order->user_id;
    }

    public function update(User $user, Order $order): bool
    {
        return $order->user_id === $user->id && $order->status === 'draft';
    }

    public function delete(User $user, Order $order): bool
    {
        return $order->user()->is($user);
    }

    public function archive(User $user, Order $order): bool
    {
        return $user->is($order->user);
    }

    public function restore(User $user, Order $order): bool
    {
        return $order->user->is($user);
    }

    public function own(User $user, Order $order): bool
    {
        return $user->owns($order);
    }

    public function ternary(User $user, Order $order): Response
    {
        return $order->user_id === $user->id ? Response::allow() : Response::deny();
    }

    public function guardStyle(User $user, Order $order): bool
    {
        if ($user->id !== $order->user_id) {
            return false;
        }

        return true;
    }

    public function ifAllow(User $user, Order $order): bool
    {
        if ($user->id === $order->user_id) {
            return true;
        }

        return false;
    }

    public function tenant(User $user, Order $order): bool
    {
        return $user->tenant_id == $order->tenant_id;
    }

    public function authHelper(User $user, Order $order): bool
    {
        return $order->user_id === auth()->id();
    }

    // ---- traps: NOT ownership ----
    public function open(User $user, Order $order): bool
    {
        return true;
    }

    public function orRole(User $user, Order $order): bool
    {
        return $user->id === $order->user_id || $user->isAdmin();
    }

    public function inputCompare(User $user, Order $order): bool
    {
        return $order->user_id === request()->input('user_id');
    }

    public function roleOnly(User $user, Order $order): bool
    {
        return $user->isAdmin();
    }

    public function negatedAllow(User $user, Order $order): bool
    {
        return $user->id !== $order->user_id;
    }

    public function elseRole(User $user, Order $order): bool
    {
        if ($user->id === $order->user_id) {
            return true;
        }

        return $user->isAdmin();
    }

    public function viaHelper(User $user, Order $order): bool
    {
        return $this->belongsTo($user, $order);
    }

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function userVsTenant(User $user, Order $order): bool
    {
        return $user->id === $order->tenant_id;
    }

    public function userVsTeam(User $user, Order $order): bool
    {
        return $user->id === $order->team_id;
    }

    public function approverRel(User $user, Order $order): bool
    {
        return $order->approver->is($user);
    }

    public function teamRel(User $user, Order $order): bool
    {
        return $order->team->is($user);
    }

    public function teamEq(User $user, Order $order): bool
    {
        return $user->team_id === $order->team_id;
    }

    private function belongsTo(User $user, Order $order): bool
    {
        return $user->id === $order->user_id;
    }
}
