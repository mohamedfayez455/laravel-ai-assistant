<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Concerns;

use Fixtures\GatewayShop\Models\User;
use Fixtures\GatewayShop\Support\OrderTracker;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Tests\Support\NativeTypesStatement;

/**
 * Boots the GatewayShop fixture (routes, guards, SQLite schema) on a Testbench
 * app. Only APIs available since Laravel 8 / Testbench 6.
 *
 * Call gatewayShopEnvironment($app) from getEnvironmentSetUp() and
 * bootGatewayShop() from setUp() after parent::setUp().
 */
trait BootsGatewayShop
{
    protected function gatewayShopPath(): string
    {
        return dirname(__DIR__).'/Fixtures/GatewayShop';
    }

    /**
     * @param  Application  $app
     */
    protected function gatewayShopEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'options' => NativeTypesStatement::options()]);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.mailers.array', ['transport' => 'array']);
        $app['config']->set('gateway.tracker', OrderTracker::class);
        $app['config']->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('auth.guards.token', ['driver' => 'gateway-token', 'provider' => 'users']);

        // Same mechanism as Sanctum/Passport's RequestGuard, without the dependency.
        $app['auth']->viaRequest('gateway-token', static function (Request $request) {
            $token = $request->bearerToken();

            return $token === null || $token === '' ? null : User::query()->where('api_token', $token)->first();
        });
    }

    protected function bootGatewayShop(): void
    {
        // Before Laravel 11, loadMigrationsFrom() runs `$this->artisan('migrate')`, which leaves a mocked
        // OutputStyle bound in the container: every later Artisan::call() then prints nothing. Run it unmocked.
        if (method_exists($this, 'withoutMockingConsoleOutput')) {
            $this->withoutMockingConsoleOutput();
        }

        $this->loadMigrationsFrom($this->gatewayShopPath().'/database/migrations');
        $this->app['view']->addLocation($this->gatewayShopPath().'/resources/views');

        // Like a host's routes/web.php: wrapped in the `web` group (session, cookies, CSRF for writes).
        Route::middleware('web')->group($this->gatewayShopPath().'/routes/web.php');
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->app['router']->getRoutes()->refreshActionLookups();
    }
}
