<?php

declare(strict_types=1);

use Fixtures\TrickyShop\Http\Controllers\TrickyController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function (): void {
    Route::get('tricky/negated', [TrickyController::class, 'negatedWhere']);
    Route::post('tricky/self-delete', [TrickyController::class, 'userDelete']);
    Route::get('tricky/fake-authz/{id}', [TrickyController::class, 'fakeAuthz']);
    Route::get('tricky/push', [TrickyController::class, 'collectionPush']);
    Route::get('tricky/user-orders/{id}', [TrickyController::class, 'loadUserById']);
    Route::get('tricky/policy/{id}', [TrickyController::class, 'policyButNoCall']);
});
