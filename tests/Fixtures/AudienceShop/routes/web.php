<?php

declare(strict_types=1);

use Fixtures\AudienceShop\Http\Controllers\AudienceController;
use Illuminate\Support\Facades\Route;

// 1. guest-like guards
Route::middleware('auth:guest,customer')->get('guest-first/{order}', [AudienceController::class, 'show']);
Route::middleware('auth:customer,guest')->get('guest-second/{order}', [AudienceController::class, 'show2']);
Route::middleware('auth:customer')->get('customer/{order}', [AudienceController::class, 'show3']);
Route::middleware('auth:sanctum,web')->get('multi/{order}', [AudienceController::class, 'show4']);
Route::middleware('auth.optional')->get('optional/{order}', [AudienceController::class, 'show5']);

// 2. id-less operations
Route::middleware('auth:customer')->get('profile', [AudienceController::class, 'profile']);
Route::middleware('auth:customer')->post('devices', [AudienceController::class, 'storeDevice']);
Route::middleware('auth:customer')->delete('cart', [AudienceController::class, 'clearCart']);
Route::middleware('auth:customer')->get('orders/{order}', [AudienceController::class, 'order']);
Route::middleware('auth:customer')->get('orders-by-input', [AudienceController::class, 'byInput']);
Route::middleware('auth:customer')->get('orders-by-helper', [AudienceController::class, 'byHelper']);
Route::middleware('auth:customer')->post('orders-by-request', [AudienceController::class, 'byRequestObject']);
Route::middleware('auth:customer')->post('orders-by-form', [AudienceController::class, 'byForm']);
Route::middleware('auth:customer')->get('orders-bulk', [AudienceController::class, 'bulk']);

// 3. staff routes
Route::middleware('auth:admin')->get('admin/orders/{order}', [AudienceController::class, 'adminOrder']);
Route::middleware(['auth', 'role:admin'])->get('admin/reports', [AudienceController::class, 'adminReports']);
Route::middleware(['auth', 'is_admin'])->get('admin/stats', [AudienceController::class, 'adminStats']);

// 4. merged entry points, one open
Route::middleware('auth:customer')->get('merge/protected/{order}', [AudienceController::class, 'mergeA']);
Route::get('merge/open/{order}', [AudienceController::class, 'mergeB']);
