<?php

declare(strict_types=1);

use Fixtures\AuthzGateShop\Http\Controllers\GateController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function (): void {
    Route::get('gate/authorizeTop/{order}', [GateController::class, 'authorizeTop']);
    Route::get('gate/gateAllowsAbort', [GateController::class, 'gateAllowsAbort']);
    Route::get('gate/gateDeniesAbort', [GateController::class, 'gateDeniesAbort']);
    Route::get('gate/canAbortUnless', [GateController::class, 'canAbortUnless']);
    Route::get('gate/cannotAbortIf', [GateController::class, 'cannotAbortIf']);
    Route::get('gate/discardedCan', [GateController::class, 'discardedCan']);
    Route::get('gate/nonDenyingIf', [GateController::class, 'nonDenyingIf']);
    Route::get('gate/conditionalAuthorize/{order}', [GateController::class, 'conditionalAuthorize']);
    Route::get('gate/invertedAllows', [GateController::class, 'invertedAllows']);
    Route::get('gate/invertedDenies', [GateController::class, 'invertedDenies']);
    Route::get('gate/invertedAbortIf', [GateController::class, 'invertedAbortIf']);
    Route::get('gate/andBypass', [GateController::class, 'andBypass']);
    Route::get('gate/earlyReturnBefore', [GateController::class, 'earlyReturnBefore']);
});
