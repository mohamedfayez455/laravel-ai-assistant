<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests;

use Illuminate\Foundation\Application;
use MohamedFayez\AiAssistant\AiAssistantServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * @param  Application  $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [AiAssistantServiceProvider::class];
    }
}
