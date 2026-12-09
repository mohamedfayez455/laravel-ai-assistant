<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// A binder declared inside a group: not at the top level of the file.
Route::middleware('auth')->group(function (): void {
    Route::bind('nest', fn ($value) => auth()->user()->quotes()->findOrFail($value));
});
