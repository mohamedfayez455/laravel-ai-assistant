<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Controllers;

use Fixtures\AuthzShop\Http\Requests\AbortUnlessRequest;
use Fixtures\AuthzShop\Http\Requests\AllowGuardBypassRequest;
use Fixtures\AuthzShop\Http\Requests\AllowGuardRequest;
use Fixtures\AuthzShop\Http\Requests\AlwaysFalseRequest;
use Fixtures\AuthzShop\Http\Requests\AlwaysTrueRequest;
use Fixtures\AuthzShop\Http\Requests\AndBypassGuardRequest;
use Fixtures\AuthzShop\Http\Requests\CannotGuardRequest;
use Fixtures\AuthzShop\Http\Requests\CanRequest;
use Fixtures\AuthzShop\Http\Requests\EarlyReturnRequest;
use Fixtures\AuthzShop\Http\Requests\GateAuthorizeRequest;
use Fixtures\AuthzShop\Http\Requests\GateRequest;
use Fixtures\AuthzShop\Http\Requests\GuardNotIdenticalRequest;
use Fixtures\AuthzShop\Http\Requests\InheritingRequest;
use Fixtures\AuthzShop\Http\Requests\InputCompareRequest;
use Fixtures\AuthzShop\Http\Requests\LoopGuardRequest;
use Fixtures\AuthzShop\Http\Requests\LooseEqRequest;
use Fixtures\AuthzShop\Http\Requests\NegatedCanRequest;
use Fixtures\AuthzShop\Http\Requests\NestedCheckRequest;
use Fixtures\AuthzShop\Http\Requests\NoAuthorizeRequest;
use Fixtures\AuthzShop\Http\Requests\NotEqualRequest;
use Fixtures\AuthzShop\Http\Requests\NotIdenticalRequest;
use Fixtures\AuthzShop\Http\Requests\NullsafeDenyRequest;
use Fixtures\AuthzShop\Http\Requests\NullsafeOwnerRequest;
use Fixtures\AuthzShop\Http\Requests\OrAllChecksRequest;
use Fixtures\AuthzShop\Http\Requests\OrBypassRequest;
use Fixtures\AuthzShop\Http\Requests\OwnedByParentRequest;
use Fixtures\AuthzShop\Http\Requests\OwnerAuthIdRequest;
use Fixtures\AuthzShop\Http\Requests\OwnerEqRequest;
use Fixtures\AuthzShop\Http\Requests\OwnerIsRequest;
use Fixtures\AuthzShop\Http\Requests\OwnsItemsRequest;
use Fixtures\AuthzShop\Http\Requests\OwnsRequest;
use Fixtures\AuthzShop\Http\Requests\PermissionRequest;
use Fixtures\AuthzShop\Http\Requests\RoleRequest;
use Fixtures\AuthzShop\Http\Requests\RouteStatusRequest;
use Fixtures\AuthzShop\Http\Requests\UnusedCheckRequest;

class FormRequestController
{
    public function alwaysTrue(AlwaysTrueRequest $request)
    {
        return response()->json([]);
    }

    public function alwaysFalse(AlwaysFalseRequest $request)
    {
        return response()->json([]);
    }

    public function can(CanRequest $request)
    {
        return response()->json([]);
    }

    public function gate(GateRequest $request)
    {
        return response()->json([]);
    }

    public function gateAuthorize(GateAuthorizeRequest $request)
    {
        return response()->json([]);
    }

    public function negatedCan(NegatedCanRequest $request)
    {
        return response()->json([]);
    }

    public function cannotGuard(CannotGuardRequest $request)
    {
        return response()->json([]);
    }

    public function unusedCheck(UnusedCheckRequest $request)
    {
        return response()->json([]);
    }

    public function role(RoleRequest $request)
    {
        return response()->json([]);
    }

    public function permission(PermissionRequest $request)
    {
        return response()->json([]);
    }

    public function ownerEq(OwnerEqRequest $request)
    {
        return response()->json([]);
    }

    public function ownerIs(OwnerIsRequest $request)
    {
        return response()->json([]);
    }

    public function ownerAuthId(OwnerAuthIdRequest $request)
    {
        return response()->json([]);
    }

    public function owns(OwnsRequest $request)
    {
        return response()->json([]);
    }

    public function notEqual(NotEqualRequest $request)
    {
        return response()->json([]);
    }

    public function notIdentical(NotIdenticalRequest $request)
    {
        return response()->json([]);
    }

    public function inputCompare(InputCompareRequest $request)
    {
        return response()->json([]);
    }

    public function guardNotIdentical(GuardNotIdenticalRequest $request)
    {
        return response()->json([]);
    }

    public function noAuthorize(NoAuthorizeRequest $request)
    {
        return response()->json([]);
    }

    public function inheriting(InheritingRequest $request)
    {
        return response()->json([]);
    }

    public function orBypass(OrBypassRequest $request)
    {
        return response()->json([]);
    }

    public function orAllChecks(OrAllChecksRequest $request)
    {
        return response()->json([]);
    }

    public function earlyReturn(EarlyReturnRequest $request)
    {
        return response()->json([]);
    }

    public function nestedCheck(NestedCheckRequest $request)
    {
        return response()->json([]);
    }

    public function loopGuard(LoopGuardRequest $request)
    {
        return response()->json([]);
    }

    public function allowGuard(AllowGuardRequest $request)
    {
        return response()->json([]);
    }

    public function allowGuardBypass(AllowGuardBypassRequest $request)
    {
        return response()->json([]);
    }

    public function abortUnless(AbortUnlessRequest $request)
    {
        return response()->json([]);
    }

    public function andBypassGuard(AndBypassGuardRequest $request)
    {
        return response()->json([]);
    }

    public function looseEq(LooseEqRequest $request)
    {
        return response()->json([]);
    }

    public function nullsafeDeny(NullsafeDenyRequest $request)
    {
        return response()->json([]);
    }

    public function nullsafeOwner(NullsafeOwnerRequest $request)
    {
        return response()->json([]);
    }

    public function routeStatus(RouteStatusRequest $request)
    {
        return response()->json([]);
    }

    public function ownsItems(OwnsItemsRequest $request)
    {
        return response()->json([]);
    }

    public function ownedByParent(OwnedByParentRequest $request)
    {
        return response()->json([]);
    }

    public function ownerEqGuest(OwnerEqRequest $request)
    {
        return response()->json([]);
    }
}
