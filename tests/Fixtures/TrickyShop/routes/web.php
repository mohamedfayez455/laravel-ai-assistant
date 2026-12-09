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
    Route::get('tricky/cache-forget', [TrickyController::class, 'cacheForget']);
    Route::get('tricky/cache-helper-forget', [TrickyController::class, 'cacheHelperForget']);
    Route::get('tricky/storage-delete', [TrickyController::class, 'storageDelete']);
    Route::get('tricky/request-merge', [TrickyController::class, 'requestMerge']);
    Route::get('tricky/collect-push', [TrickyController::class, 'collectPush']);
    Route::get('tricky/typed-delete/{order}', [TrickyController::class, 'typedDelete']);
    Route::get('tricky/query-update/{id}', [TrickyController::class, 'queryUpdate']);
    Route::get('tricky/db-insert', [TrickyController::class, 'dbTableInsert']);
    Route::get('tricky/untyped-save/{thing}', [TrickyController::class, 'untypedSave']);
});
