<?php

declare(strict_types=1);

use Fixtures\CleanShop\Http\Controllers\OrderController;
use Fixtures\CleanShop\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->prefix('api')->group(function (): void {
    Route::get('orders', [OrderController::class, 'index'])->name('api.orders.index');
    Route::get('orders/{order}', [OrderController::class, 'show'])->name('api.orders.show');
    Route::post('orders', [OrderController::class, 'store'])->name('api.orders.store');
    Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->name('api.orders.cancel');
    Route::get('profile', [ProfileController::class, 'show'])->name('api.profile.show');
});
