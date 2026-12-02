<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant;

use Illuminate\Support\ServiceProvider;
use MohamedFayez\AiAssistant\Console\DiscoverCommand;

final class AiAssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ai-assistant.php', 'ai-assistant');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/ai-assistant.php' => $this->app->configPath('ai-assistant.php'),
            ], 'ai-assistant-config');

            $this->commands([
                DiscoverCommand::class,
            ]);
        }
    }
}
