<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Http\Controllers\ChatController;

// Loaded only when ai-assistant.http.enabled is true. POST only; never a tool.
Route::middleware((array) config('ai-assistant.http.middleware', ['web', 'auth', 'throttle:20,1']))
    ->prefix(trim((string) config('ai-assistant.http.prefix', 'ai-assistant'), '/'))
    ->group(static function (): void {
        Route::post('chat', ChatController::class)->name('ai-assistant.chat');
    });
