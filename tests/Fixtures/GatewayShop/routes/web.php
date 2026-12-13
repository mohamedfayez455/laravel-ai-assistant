<?php

declare(strict_types=1);

use Fixtures\GatewayShop\Http\Controllers\AdminOrderController;
use Fixtures\GatewayShop\Http\Controllers\ApiOrderController;
use Fixtures\GatewayShop\Http\Controllers\OrderController;
use Fixtures\GatewayShop\Http\Controllers\PostController;
use Fixtures\GatewayShop\Http\Controllers\ReportController;
use Fixtures\GatewayShop\Http\Controllers\WhoamiController;
use Fixtures\GatewayShop\Http\Middleware\TouchLastSeen;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function (): void {
    Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
    // Registered BEFORE orders/{order}: for order = "export" this route wins (shadowing).
    Route::get('orders/export', [OrderController::class, 'export'])->name('orders.export');
    // A bookkeeping write on every request (last_seen_at) outside the action: a runtime note, never a conflict.
    Route::get('orders/count', [OrderController::class, 'count'])->middleware(TouchLastSeen::class)->name('orders.count');
    Route::get('orders/{order}', [OrderController::class, 'show'])->where('order', '[0-9]+')->name('orders.show');
    Route::get('orders/{order}/invoice', [OrderController::class, 'invoice'])->name('orders.invoice');
    Route::get('orders/{order}/summary', [OrderController::class, 'summary'])->name('orders.summary');
    Route::get('orders/{order}/track', [OrderController::class, 'track'])->name('orders.track');
    Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
    Route::delete('orders/{order}', [OrderController::class, 'destroy'])->name('orders.destroy');
    Route::get('everyone/orders', [OrderController::class, 'everyone'])->name('orders.everyone');
    Route::get('legacy/orders', [OrderController::class, 'legacy'])->name('orders.legacy');
    Route::get('posts/{post:slug}', [PostController::class, 'show'])->name('posts.show');
    Route::get('whoami', WhoamiController::class)->name('whoami');
    Route::get('reports/summary', [ReportController::class, 'summary'])->middleware('throttle:2,1')->name('reports.summary');
});

Route::middleware('auth:admin')->get('admin/orders', [AdminOrderController::class, 'index'])->name('admin.orders.index');

Route::middleware('auth:token')->get('api/orders', [ApiOrderController::class, 'index'])->name('api.orders.index');

// Closure routes are never tools.
Route::middleware('auth')->get('ping', fn () => response()->json(['pong' => true]));
