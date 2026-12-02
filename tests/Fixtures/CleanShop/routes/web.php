<?php

declare(strict_types=1);

use Fixtures\CleanShop\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

// Same handler as the api 'orders' index — exercises route→operation merging:
// two routes, one business operation.
Route::middleware('auth')->group(function (): void {
    Route::get('orders', [OrderController::class, 'index'])->name('web.orders.index');
});
