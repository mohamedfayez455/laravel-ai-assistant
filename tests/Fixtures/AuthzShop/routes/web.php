<?php

declare(strict_types=1);

use Fixtures\AuthzShop\Http\Controllers\ArrayMiddlewareController;
use Fixtures\AuthzShop\Http\Controllers\CtorController;
use Fixtures\AuthzShop\Http\Controllers\FormRequestController;
use Fixtures\AuthzShop\Http\Controllers\HasMiddlewareController;
use Fixtures\AuthzShop\Http\Controllers\InheritedAuthController;
use Fixtures\AuthzShop\Http\Controllers\NestedParentController;
use Fixtures\AuthzShop\Http\Controllers\OptionsController;
use Fixtures\AuthzShop\Http\Controllers\OverriddenCtorController;
use Fixtures\AuthzShop\Http\Controllers\ParentCalledController;
use Fixtures\AuthzShop\Http\Controllers\PlainController;
use Fixtures\AuthzShop\Http\Controllers\ResourceController;
use Fixtures\AuthzShop\Http\Controllers\ResourceExceptController;
use Illuminate\Support\Facades\Route;

Route::get('ctor/items', [CtorController::class, 'index']);
Route::get('ctor/items/{order}', [CtorController::class, 'show']);
Route::put('ctor/items/{order}', [CtorController::class, 'update']);
Route::get('arr/items/{order}', [ArrayMiddlewareController::class, 'show']);
Route::put('arr/items/{order}', [ArrayMiddlewareController::class, 'update']);
Route::post('arr/items/{order}/other', [ArrayMiddlewareController::class, 'other']);
Route::get('res/items', [ResourceController::class, 'index']);
Route::get('res/items/{order}', [ResourceController::class, 'show']);
Route::post('res/items', [ResourceController::class, 'store']);
Route::put('res/items/{order}', [ResourceController::class, 'update']);
Route::delete('res/items/{order}', [ResourceController::class, 'destroy']);
Route::get('res/export', [ResourceController::class, 'export']);
Route::get('rex/items', [ResourceExceptController::class, 'index']);
Route::get('rex/items/{order}', [ResourceExceptController::class, 'show']);
Route::get('hm/items', [HasMiddlewareController::class, 'index']);
Route::get('hm/items/{order}', [HasMiddlewareController::class, 'show']);
Route::get('hm/items/{order}/edit', [HasMiddlewareController::class, 'edit']);
Route::put('hm/items/{order}', [HasMiddlewareController::class, 'update']);
Route::get('inh/items', [InheritedAuthController::class, 'index']);
Route::get('ovr/items', [OverriddenCtorController::class, 'index']);
Route::get('par/items', [ParentCalledController::class, 'index']);
Route::get('plain/items', [PlainController::class, 'index']);

// Same handler reached by an open route and a route-level-auth route: the constructor's
// auth covers both, so there is no protected/open conflict.
Route::get('ctor/alias', [CtorController::class, 'index']);
Route::middleware('auth')->get('ctor/alias-auth', [CtorController::class, 'index']);

// No constructor auth here: this IS a real protected/open mismatch.
Route::get('plain/alias', [PlainController::class, 'index']);
Route::middleware('auth')->get('plain/alias-auth', [PlainController::class, 'index']);

Route::middleware('auth')->post('fr/alwaysTrue/{order}', [FormRequestController::class, 'alwaysTrue']);
Route::middleware('auth')->post('fr/alwaysFalse/{order}', [FormRequestController::class, 'alwaysFalse']);
Route::middleware('auth')->post('fr/can/{order}', [FormRequestController::class, 'can']);
Route::middleware('auth')->post('fr/gate/{order}', [FormRequestController::class, 'gate']);
Route::middleware('auth')->post('fr/gateAuthorize/{order}', [FormRequestController::class, 'gateAuthorize']);
Route::middleware('auth')->post('fr/negatedCan/{order}', [FormRequestController::class, 'negatedCan']);
Route::middleware('auth')->post('fr/cannotGuard/{order}', [FormRequestController::class, 'cannotGuard']);
Route::middleware('auth')->post('fr/unusedCheck/{order}', [FormRequestController::class, 'unusedCheck']);
Route::middleware('auth')->post('fr/role/{order}', [FormRequestController::class, 'role']);
Route::middleware('auth')->post('fr/permission/{order}', [FormRequestController::class, 'permission']);
Route::middleware('auth')->post('fr/ownerEq/{order}', [FormRequestController::class, 'ownerEq']);
Route::middleware('auth')->post('fr/ownerIs/{order}', [FormRequestController::class, 'ownerIs']);
Route::middleware('auth')->post('fr/ownerAuthId/{order}', [FormRequestController::class, 'ownerAuthId']);
Route::middleware('auth')->post('fr/owns/{order}', [FormRequestController::class, 'owns']);
Route::middleware('auth')->post('fr/notEqual/{order}', [FormRequestController::class, 'notEqual']);
Route::middleware('auth')->post('fr/notIdentical/{order}', [FormRequestController::class, 'notIdentical']);
Route::middleware('auth')->post('fr/inputCompare/{order}', [FormRequestController::class, 'inputCompare']);
Route::middleware('auth')->post('fr/guardNotIdentical/{order}', [FormRequestController::class, 'guardNotIdentical']);
Route::middleware('auth')->post('fr/noAuthorize/{order}', [FormRequestController::class, 'noAuthorize']);
Route::middleware('auth')->post('fr/inheriting/{order}', [FormRequestController::class, 'inheriting']);

Route::get('opt/items', [OptionsController::class, 'index']);
Route::middleware('auth')->get('opt/items-auth', [OptionsController::class, 'index']);
Route::get('opt/items/{order}', [OptionsController::class, 'show']);
Route::middleware('auth')->get('opt/items-auth/{order}', [OptionsController::class, 'show']);
Route::get('nested/items', [NestedParentController::class, 'index']);
Route::middleware('auth')->post('fr/orBypass/{order}', [FormRequestController::class, 'orBypass']);
Route::middleware('auth')->post('fr/orAllChecks/{order}', [FormRequestController::class, 'orAllChecks']);
Route::middleware('auth')->post('fr/earlyReturn/{order}', [FormRequestController::class, 'earlyReturn']);
Route::middleware('auth')->post('fr/nestedCheck/{order}', [FormRequestController::class, 'nestedCheck']);
Route::middleware('auth')->post('fr/loopGuard/{order}', [FormRequestController::class, 'loopGuard']);
Route::middleware('auth')->post('fr/allowGuard/{order}', [FormRequestController::class, 'allowGuard']);
Route::middleware('auth')->post('fr/allowGuardBypass/{order}', [FormRequestController::class, 'allowGuardBypass']);
Route::middleware('auth')->post('fr/abortUnless/{order}', [FormRequestController::class, 'abortUnless']);
Route::middleware('auth')->post('fr/andBypassGuard/{order}', [FormRequestController::class, 'andBypassGuard']);
Route::middleware('auth')->post('fr/looseEq/{order}', [FormRequestController::class, 'looseEq']);
Route::middleware('auth')->post('fr/nullsafeDeny/{order}', [FormRequestController::class, 'nullsafeDeny']);
Route::middleware('auth')->post('fr/nullsafeOwner/{order}', [FormRequestController::class, 'nullsafeOwner']);
Route::middleware('auth')->post('fr/routeStatus/{order}', [FormRequestController::class, 'routeStatus']);
Route::middleware('auth')->post('fr/ownsItems/{order}', [FormRequestController::class, 'ownsItems']);
Route::middleware('auth')->post('fr/ownedByParent/{order}', [FormRequestController::class, 'ownedByParent']);
Route::post('fr/ownerEqGuest/{order}', [FormRequestController::class, 'ownerEqGuest']);
