<?php

declare(strict_types=1);

use App\Http\Controllers\DummyController;
use App\Http\Controllers\PhotoController;
use App\Http\Controllers\VideoController;
use Illuminate\Support\Facades\Route;

// Two chained ->middleware() calls must BOTH survive (accumulate, not overwrite).
Route::middleware('auth')->middleware('can:edit')->get('accumulate', [DummyController::class, 'show']);

// resource ->only(): must emit ONLY index and show.
Route::resource('photos', PhotoController::class)->only(['index', 'show']);

// apiResource ->except(): must drop destroy (and create/edit by api default).
Route::apiResource('videos', VideoController::class)->except(['destroy']);

// Routes declared in an else branch must still be found.
if (PHP_INT_SIZE === 0) {
    Route::get('if-branch', [DummyController::class, 'a']);
} else {
    Route::get('else-branch', [DummyController::class, 'b']);
}
