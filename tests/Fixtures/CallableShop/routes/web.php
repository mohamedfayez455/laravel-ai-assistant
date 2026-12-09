<?php

declare(strict_types=1);

use Fixtures\CallableShop\Http\Controllers\CallableController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function (): void {
    Route::get('callable/mapped', [CallableController::class, 'mapped']);
    Route::get('callable/authorized/{order}', [CallableController::class, 'authorized']);
    Route::post('callable/validated/{order}', [CallableController::class, 'validated']);
});
