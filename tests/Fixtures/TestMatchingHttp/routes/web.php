<?php

declare(strict_types=1);

use Fixtures\TestMatchingHttp\Http\Controllers\PageController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PageController::class, 'root']);
Route::put('api/users/me', [PageController::class, 'updateMe']);
Route::put('api/users/{user}', [PageController::class, 'updateUser']);
Route::get('api/orders/export', [PageController::class, 'exportAll']);
Route::get('api/orders/{order}', [PageController::class, 'showOrder']);
Route::get('api/widgets/{widget}', [PageController::class, 'showWidget'])->name('widgets.show');
Route::get('api/cached/{key}', [PageController::class, 'cachedKey']);
Route::get('api/absolute', [PageController::class, 'absolute']);
Route::get('api/config', [PageController::class, 'config']);
Route::get('api/interpolated', [PageController::class, 'interpolated']);
Route::get('api/pest-get', [PageController::class, 'pestGet']);
Route::post('api/pest-post', [PageController::class, 'pestPost']);
