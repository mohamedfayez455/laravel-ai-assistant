<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Http\Controllers;

use Fixtures\OwnershipShop\Models\Order;

class AbilityController
{
    public function view(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json([]);
    }

    public function update(Order $order)
    {
        $this->authorize('update', $order);

        return response()->json([]);
    }

    public function delete(Order $order)
    {
        $this->authorize('delete', $order);

        return response()->json([]);
    }

    public function archive(Order $order)
    {
        $this->authorize('archive', $order);

        return response()->json([]);
    }

    public function restore(Order $order)
    {
        $this->authorize('restore', $order);

        return response()->json([]);
    }

    public function own(Order $order)
    {
        $this->authorize('own', $order);

        return response()->json([]);
    }

    public function ternary(Order $order)
    {
        $this->authorize('ternary', $order);

        return response()->json([]);
    }

    public function guardStyle(Order $order)
    {
        $this->authorize('guardStyle', $order);

        return response()->json([]);
    }

    public function ifAllow(Order $order)
    {
        $this->authorize('ifAllow', $order);

        return response()->json([]);
    }

    public function tenant(Order $order)
    {
        $this->authorize('tenant', $order);

        return response()->json([]);
    }

    public function authHelper(Order $order)
    {
        $this->authorize('authHelper', $order);

        return response()->json([]);
    }

    public function open(Order $order)
    {
        $this->authorize('open', $order);

        return response()->json([]);
    }

    public function orRole(Order $order)
    {
        $this->authorize('orRole', $order);

        return response()->json([]);
    }

    public function inputCompare(Order $order)
    {
        $this->authorize('inputCompare', $order);

        return response()->json([]);
    }

    public function roleOnly(Order $order)
    {
        $this->authorize('roleOnly', $order);

        return response()->json([]);
    }

    public function negatedAllow(Order $order)
    {
        $this->authorize('negatedAllow', $order);

        return response()->json([]);
    }

    public function elseRole(Order $order)
    {
        $this->authorize('elseRole', $order);

        return response()->json([]);
    }

    public function viaHelper(Order $order)
    {
        $this->authorize('viaHelper', $order);

        return response()->json([]);
    }
}
