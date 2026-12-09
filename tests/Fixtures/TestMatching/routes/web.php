<?php

declare(strict_types=1);

use Fixtures\TestMatching\Http\Controllers\HomeController;
use Fixtures\TestMatching\Http\Controllers\InvoiceController;
use Fixtures\TestMatching\Http\Controllers\OrderController;
use Fixtures\TestMatching\Http\Controllers\ReportController;
use Fixtures\TestMatching\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('api/users', [UserController::class, 'index'])->name('users.list');
Route::post('api/orders', [OrderController::class, 'store'])->name('orders.store');
Route::post('api/orders/{order}/cancel', [OrderController::class, 'cancel']);
Route::put('api/invoices/{invoice}', [InvoiceController::class, 'update']);
Route::get('api/reports/export', [ReportController::class, 'export']);
