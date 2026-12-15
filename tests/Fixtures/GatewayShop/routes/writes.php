<?php

declare(strict_types=1);

use Fixtures\GatewayShop\Http\Controllers\ApiShopOrderController;
use Fixtures\GatewayShop\Http\Controllers\CounterController;
use Fixtures\GatewayShop\Http\Controllers\ShopWriteController;
use Illuminate\Support\Facades\Route;

// Loaded only by WriteGatewayTestCase (no wrapping group: this file declares its own), so the
// GatewayShop golden discovery and manifest files do not change.
Route::middleware(['web', 'auth'])->group(function (): void {
    Route::post('shop/orders', [ShopWriteController::class, 'store'])->name('shop.orders.store');
    Route::post('shop/orders/bulk', [ShopWriteController::class, 'bulk'])->name('shop.orders.bulk');
    Route::patch('shop/orders/{order}', [ShopWriteController::class, 'update'])->where('order', '[0-9]+')->name('shop.orders.update');
    Route::post('shop/orders/{order}/notes', [ShopWriteController::class, 'addNote'])->where('order', '[0-9]+')->name('shop.orders.notes');
    Route::post('shop/orders/{order}/archive', [ShopWriteController::class, 'archive'])->where('order', '[0-9]+')->name('shop.orders.archive');
    Route::put('shop/orders/{order}/boom', [ShopWriteController::class, 'boom'])->where('order', '[0-9]+')->name('shop.orders.boom');
    Route::post('shop/counter', [CounterController::class, 'increment'])->name('shop.counter.increment');
    Route::post('shop/feedback', [ShopWriteController::class, 'feedback'])->name('shop.feedback');
    Route::match(['GET', 'POST'], 'shop/mixed', [ShopWriteController::class, 'mixed'])->name('shop.mixed');
});

Route::middleware(['web', 'auth:token'])->post('api/shop/orders', [ApiShopOrderController::class, 'store'])->name('api.shop.orders.store');
