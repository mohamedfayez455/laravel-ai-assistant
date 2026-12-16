<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests;

use Fixtures\GatewayShop\Models\Order;
use Fixtures\GatewayShop\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Execution\ExecutionGateway;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Execution\ToolResult;
use MohamedFayez\AiAssistant\Tests\Concerns\BootsGatewayShop;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * Base for tests that run real tools against the GatewayShop fixture: discovery
 * and publication are done for real, then optionally extended with hand-built
 * tools bound to test-only routes (`__t/...`).
 */
abstract class GatewayShopTestCase extends TestCase
{
    use BootsGatewayShop;

    protected string $dir;

    protected User $alice;

    protected User $bob;

    protected Order $aliceOrder;

    protected Order $bobOrder;

    protected function setUp(): void
    {
        // Unique per process and test: concurrent phpunit runs must never share (or race on) a directory.
        $this->dir = sys_get_temp_dir().'/ai-gw-'.getmypid().'-'.uniqid('', true);
        if (! is_dir($this->dir.'/sessions') && ! @mkdir($this->dir.'/sessions', 0755, true) && ! is_dir($this->dir.'/sessions')) {
            throw new \RuntimeException('Cannot create '.$this->dir);
        }

        parent::setUp();

        $this->bootGatewayShop();

        $this->alice = User::create(['name' => 'Alice', 'api_token' => 'token-alice']);
        $this->bob = User::create(['name' => 'Bob', 'api_token' => 'token-bob']);
        $this->aliceOrder = Order::create(['user_id' => $this->alice->id, 'status' => 'open', 'total' => 10, 'secret' => 'alice-secret']);
        $this->bobOrder = Order::create(['user_id' => $this->bob->id, 'status' => 'open', 'total' => 20, 'secret' => 'bob-secret']);
        Order::create(['user_id' => $this->alice->id, 'status' => 'open', 'total' => 5, 'secret' => 'alice-secret-3']);
        Order::create(['user_id' => $this->alice->id, 'status' => 'closed', 'total' => 30, 'secret' => 'alice-secret-2']);

        $this->publishRealTools();
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->dir);

        parent::tearDown();
    }

    protected function getEnvironmentSetUp($app): void
    {
        $this->gatewayShopEnvironment($app);
        $app['config']->set('ai-assistant.storage.cache_path', $this->dir.'/cache');
        $app['config']->set('ai-assistant.storage.reports_path', $this->dir);
        $app['config']->set('ai-assistant.tools.manifest_path', $this->dir.'/tools/manifest.json');
        $app['config']->set('ai-assistant.review.overrides_path', $this->dir.'/overrides.json');
        $app['config']->set('ai-assistant.review.lock_path', $this->dir.'/review.lock');
        $app['config']->set('ai-assistant.audit.enabled', false);
        // Forced-read tests opt in; the shipped default is off.
        $app['config']->set('ai-assistant.tools.allow_forced_reads', true);
        $app['config']->set('session.driver', 'file');
        $app['config']->set('session.files', $this->dir.'/sessions');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.url', 'http://shop.test');
    }

    private function rrmdir(string $dir): void
    {
        foreach (glob($dir.'/{,.}*', GLOB_BRACE) ?: [] as $entry) {
            if (in_array(basename($entry), ['.', '..'], true)) {
                continue;
            }
            is_dir($entry) ? $this->rrmdir($entry) : @unlink($entry);
        }
        @rmdir($dir);
    }

    protected function publishRealTools(): void
    {
        self::assertSame(0, Artisan::call('ai:discover', ['--path' => dirname(__DIR__).'/tests/Fixtures/GatewayShop', '--source' => 'runtime', '--format' => 'json']));
        self::assertSame(0, Artisan::call('ai:publish-tools'));
    }

    /**
     * A hand-built tool bound to a test route (a Closure action) with no arguments.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $binding
     */
    protected function handTool(string $name, string $uri, array $schema = [], array $binding = []): ToolDefinition
    {
        return new ToolDefinition($name, $name, 'Hand-built test tool.', $schema + [
            'type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false,
        ], $binding + [
            'method' => 'GET', 'uri' => $uri, 'route_name' => null, 'action' => 'Closure',
            'path_params' => [], 'query_params' => [], 'auth_guards' => [],
        ]);
    }

    /**
     * Add hand-built tools to the published manifest (hash recomputed).
     */
    protected function addTools(ToolDefinition ...$tools): void
    {
        $path = (string) config('ai-assistant.tools.manifest_path');
        $manifest = ToolManifest::load($path, ToolManifest::configuredKey());
        $new = ToolManifest::create($manifest->generatedAt, $manifest->packageVersion, $manifest->report, array_merge($manifest->tools, $tools), [], ToolManifest::configuredKey());
        file_put_contents($path, $new->toJson());
    }

    /**
     * @param  array<string, mixed>  $args
     */
    protected function execute(string $tool, array $args, ?GuardAuthContext $ctx): ToolResult
    {
        return $this->app->make(ExecutionGateway::class)->execute($tool, $args, $ctx ?? GuardAuthContext::current());
    }

    protected function addRoute(string $uri, callable $action, string $middleware = 'auth'): void
    {
        Route::middleware(['web', $middleware])->get($uri, $action);
    }
}
