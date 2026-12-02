<?php

declare(strict_types=1);

use Fixtures\LegacyShop\Http\Controllers\LegacyOrderController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('legacy/orders')->group(function (): void {
    // 'export' must be declared before '{id}' to win the match.
    Route::get('export', [LegacyOrderController::class, 'export'])->name('legacy.orders.export');
    Route::get('{id}', [LegacyOrderController::class, 'show'])->name('legacy.orders.show');
    Route::post('{id}', [LegacyOrderController::class, 'update'])->name('legacy.orders.update');
});

// Deliberately NO auth middleware on a destructive route — should be flagged.
Route::delete('legacy/orders/{id}', [LegacyOrderController::class, 'destroy'])->name('legacy.orders.destroy');

// Closure route — not analyzable, should be reported as skipped.
Route::get('legacy/health', fn () => 'ok');
