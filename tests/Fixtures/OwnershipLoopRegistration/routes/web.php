<?php

declare(strict_types=1);

use Fixtures\OwnershipLoopRegistration\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->get('orders/{order}', [OrderController::class, 'show']);
