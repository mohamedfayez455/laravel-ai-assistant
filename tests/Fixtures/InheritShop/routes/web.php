<?php

declare(strict_types=1);

use Acme\Crud\ExternalController;
use Fixtures\InheritShop\Http\Controllers\GhostController;
use Fixtures\InheritShop\Http\Controllers\OrderController;
use Fixtures\InheritShop\Http\Controllers\WidgetController;
use Illuminate\Support\Facades\Route;

Route::delete('orders/{order}', [OrderController::class, 'destroy']);
Route::put('orders/{order}', [OrderController::class, 'update']);
Route::post('orders/{order}/archive', [OrderController::class, 'archive']);
Route::post('orders', [OrderController::class, 'store']);
Route::post('invoices', [OrderController::class, 'invoice']);
Route::post('audits', [OrderController::class, 'audit']);
Route::post('ledger', [OrderController::class, 'ledger']);
Route::post('orders/{order}/refund', [OrderController::class, 'refund']);
Route::delete('widgets/{id}', [WidgetController::class, 'destroy']);
Route::get('ghosts', [GhostController::class, 'index']);
Route::get('external', [ExternalController::class, 'index']);
