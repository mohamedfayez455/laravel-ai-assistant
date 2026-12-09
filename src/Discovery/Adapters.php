<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

use MohamedFayez\AiAssistant\Analysis\AuthHelpers;
use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;

/**
 * Run-scoped holder of the active AdapterConfig for the static AST predicates (which cannot receive it as an
 * argument). The discovery engine activates it for one discover() call and always deactivates it afterwards.
 */
final class Adapters
{
    private static ?AdapterConfig $config = null;

    private static ?AdapterConfig $default = null;

    public static function activate(AdapterConfig $config, CodebaseIndex $index): void
    {
        self::$config = $config;
        AuthHelpers::activate($config->authHelpers, $config->authIdMethods, $index);
    }

    public static function deactivate(): void
    {
        self::$config = null;
        AuthHelpers::deactivate();
    }

    public static function config(): AdapterConfig
    {
        return self::$config ?? clone (self::$default ??= new AdapterConfig);
    }
}
