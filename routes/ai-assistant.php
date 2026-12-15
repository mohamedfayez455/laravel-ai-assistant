<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Http\Controllers\ChatController;
use MohamedFayez\AiAssistant\Http\Controllers\ConfirmationController;

// Loaded only when ai-assistant.http.enabled is true. POST only; never a tool.
Route::middleware((array) config('ai-assistant.http.middleware', ['web', 'auth', 'throttle:20,1']))
    ->prefix(trim((string) config('ai-assistant.http.prefix', 'ai-assistant'), '/'))
    ->group(static function (): void {
        Route::post('chat', ChatController::class)->name('ai-assistant.chat');

        // Pending writes: only with tools.allow_writes, so with writes off `route:list` is exactly the 1.4 one.
        // The controller re-checks the switch on every request (cached routes survive a config change).
        if ((bool) config('ai-assistant.tools.allow_writes', false)) {
            Route::get('confirmations/{confirmation}', [ConfirmationController::class, 'show'])
                ->where('confirmation', '[0-9a-f]{32}')->name('ai-assistant.confirmations.show');
            Route::post('confirmations/{confirmation}', [ConfirmationController::class, 'confirm'])
                ->where('confirmation', '[0-9a-f]{32}')->name('ai-assistant.confirmations.confirm');
            Route::post('confirmations/{confirmation}/cancel', [ConfirmationController::class, 'cancel'])
                ->where('confirmation', '[0-9a-f]{32}')->name('ai-assistant.confirmations.cancel');
        }
    });
