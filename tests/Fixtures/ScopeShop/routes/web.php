<?php

declare(strict_types=1);

use Fixtures\ScopeShop\Http\Controllers\ScopeController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function (): void {
    Route::get('scope/ownIndex/{id}', [ScopeController::class, 'ownIndex']);
    Route::get('scope/relIndex/{id}', [ScopeController::class, 'relIndex']);
    Route::get('scope/varIndex/{id}', [ScopeController::class, 'varIndex']);
    Route::delete('scope/writeOwn/{id}', [ScopeController::class, 'writeOwn']);
    Route::get('scope/serviceRows/{id}', [ScopeController::class, 'serviceRows']);
    Route::get('scope/depth3Rows/{id}', [ScopeController::class, 'depth3Rows']);
    Route::get('scope/reqDefault/{id}', [ScopeController::class, 'reqDefault']);
    Route::get('scope/reqElvis/{id}', [ScopeController::class, 'reqElvis']);
    Route::get('scope/managerAttr/{id}', [ScopeController::class, 'managerAttr']);
    Route::get('scope/deepOwnerAttr/{id}', [ScopeController::class, 'deepOwnerAttr']);
    Route::get('scope/userFind/{id}', [ScopeController::class, 'userFind']);
    Route::get('scope/userNewQuery/{id}', [ScopeController::class, 'userNewQuery']);
    Route::get('scope/userGetKey/{id}', [ScopeController::class, 'userGetKey']);
    Route::get('scope/userNullsafe/{id}', [ScopeController::class, 'userNullsafe']);
    Route::get('scope/reqLikeVariable/{id}', [ScopeController::class, 'reqLikeVariable']);
    Route::get('scope/conditionalScope/{id}', [ScopeController::class, 'conditionalScope']);
    Route::get('scope/countThenFind/{id}', [ScopeController::class, 'countThenFind']);
    Route::get('scope/existsThenFind/{id}', [ScopeController::class, 'existsThenFind']);
    Route::get('scope/orWhereWidened/{id}', [ScopeController::class, 'orWhereWidened']);
    Route::get('scope/withoutScopes/{id}', [ScopeController::class, 'withoutScopes']);
    Route::get('scope/discardedQuery/{id}', [ScopeController::class, 'discardedQuery']);
    Route::get('scope/scopedVariableUnused/{id}', [ScopeController::class, 'scopedVariableUnused']);
    Route::get('scope/belongsToManager/{id}', [ScopeController::class, 'belongsToManager']);
    Route::get('scope/serviceCountOnly/{id}', [ScopeController::class, 'serviceCountOnly']);
    Route::get('scope/serviceDiscarded/{id}', [ScopeController::class, 'serviceDiscarded']);
    Route::get('scope/serviceConditional/{id}', [ScopeController::class, 'serviceConditional']);
    Route::get('scope/depth3CountOnly/{id}', [ScopeController::class, 'depth3CountOnly']);
    Route::get('scope/afterForeachReturn/{id}', [ScopeController::class, 'afterForeachReturn']);
    Route::get('scope/afterSwitchReturn/{id}', [ScopeController::class, 'afterSwitchReturn']);
    Route::get('scope/afterTryReturn/{id}', [ScopeController::class, 'afterTryReturn']);
    Route::get('scope/kindMissing/{id}', [ScopeController::class, 'kindMissing']);
    Route::get('scope/kindPresent/{id}', [ScopeController::class, 'kindPresent']);
});
Route::get('guest/scope/guestOwn/{id}', [ScopeController::class, 'guestOwn']);
