<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// A top-level binder in a nested routes/ directory.
Route::bind('deep', fn ($value) => auth()->user()->quotes()->findOrFail($value));
