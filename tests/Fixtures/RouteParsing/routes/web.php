<?php

declare(strict_types=1);

use App\Http\Controllers\CommentController;
use App\Http\Controllers\DummyController;
use App\Http\Controllers\OrderController;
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

// Default wildcards: singular resource name; update = PUT|PATCH.
Route::resource('orders', OrderController::class);

// Nested resource with a hyphenated segment.
Route::resource('photos.comments', CommentController::class)->only(['show']);

// ->parameters() override and ->names() map.
Route::resource('invoices', OrderController::class)->only(['show', 'update'])
    ->parameters(['invoices' => 'invoice_no'])
    ->names(['show' => 'inv.view']);

// Dynamic URI / verbs cannot be resolved statically.
$dynamic = 'x';
Route::get($dynamic, [DummyController::class, 'a']);
Route::match($verbs, 'dyn-match', [DummyController::class, 'a']);

// Shallow nesting and ->names('prefix') string form.
Route::resource('posts.notes', CommentController::class)->shallow()->only(['index', 'show']);
Route::resource('tags', OrderController::class)->only(['index'])->names('labels');
