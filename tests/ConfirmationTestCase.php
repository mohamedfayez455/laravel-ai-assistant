<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests;

use Carbon\Carbon;
use Fixtures\GatewayShop\Models\Order;
use Fixtures\GatewayShop\Models\User;
use Illuminate\Support\Facades\Event;
use MohamedFayez\AiAssistant\Audit\Events\WriteCancelled;
use MohamedFayez\AiAssistant\Audit\Events\WriteConfirmed;
use MohamedFayez\AiAssistant\Audit\Events\WriteExecuted;
use MohamedFayez\AiAssistant\Audit\Events\WriteExpired;
use MohamedFayez\AiAssistant\Audit\Events\WriteProposed;
use MohamedFayez\AiAssistant\Audit\Events\WriteRefused;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationManager;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationStore;
use MohamedFayez\AiAssistant\Confirmation\PendingConfirmation;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Testing\FakeLlmProvider;

/**
 * GatewayShop + its write routes, the write tools signed off and published, the HTTP routes (chat and
 * confirmations) enabled, audit records captured (log file and events). Origin = app.url = http://localhost,
 * so a proposal made from PHP can be confirmed over HTTP in the same test.
 */
abstract class ConfirmationTestCase extends WriteGatewayTestCase
{
    /** @var list<string> */
    protected array $signed = ['counter.increment', 'shop_write.update', 'shop_write.create', 'shop_write.add_note', 'shop_write.archive', 'shop_write.boom', 'api_shop_order.create'];

    /** @var array<string, list<object>> */
    protected array $events = [];

    protected FakeLlmProvider $llm;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('app.url', 'http://localhost');
        $app['config']->set('ai-assistant.http.enabled', true);
        $app['config']->set('ai-assistant.http.middleware', ['web', 'auth']);
        // The routes are registered at boot only with writes on; tests that need them off flip the config at runtime.
        $app['config']->set('ai-assistant.tools.allow_writes', true);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.stores.nothing', ['driver' => 'null']);
        $app['config']->set('ai-assistant.audit.enabled', true);
        $app['config']->set('ai-assistant.audit.channel', 'writes_audit');
        $app['config']->set('logging.channels.writes_audit', ['driver' => 'single', 'path' => $this->dir.'/audit.log', 'level' => 'debug']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([WriteProposed::class, WriteConfirmed::class, WriteExecuted::class, WriteCancelled::class, WriteExpired::class, WriteRefused::class] as $class) {
            Event::listen($class, function (object $event) use ($class): void {
                $this->events[$class][] = $event;
            });
        }

        $this->republish();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Sign off the write tools (reason overridable per slug), switch writes on and publish.
     *
     * @param  array<string, string>  $reasons
     */
    protected function republish(array $reasons = []): void
    {
        $overrides = [];
        foreach ($this->signed as $slug) {
            $overrides[$slug] = $this->signoff($slug, $reasons[$slug] ?? 'Reviewed by the shop team: the policy checks ownership.');
        }

        $this->writeOverrides($overrides);
        $this->allowWrites();
        self::assertSame(0, $this->publish());
    }

    protected function ctx(?User $user = null, string $guard = 'web', array $headers = [], mixed $tenant = null): GuardAuthContext
    {
        return GuardAuthContext::for($user ?? $this->alice, $guard, $headers, $tenant);
    }

    protected function mgr(): ConfirmationManager
    {
        return $this->app->make(ConfirmationManager::class);
    }

    protected function store(): ConfirmationStore
    {
        return $this->app->make(ConfirmationStore::class);
    }

    protected function proposeCounter(?GuardAuthContext $ctx = null, ?string $chatId = null): PendingConfirmation
    {
        return $this->mgr()->propose('counter_increment', [], $ctx ?? $this->ctx(), $chatId);
    }

    protected function total(): int
    {
        return (int) Order::query()->find($this->aliceOrder->id)->total;
    }

    /**
     * @return list<object>
     */
    protected function events(string $class): array
    {
        return $this->events[$class] ?? [];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    protected function confirmHttp(string $id, ?User $as = null, array $body = [], array $headers = ['X-Requested-With' => 'XMLHttpRequest'], string $suffix = '', string $host = 'http://localhost')
    {
        return $this->actingAs($as ?? $this->alice)->withHeaders($headers)->postJson($host.'/ai-assistant/confirmations/'.$id.$suffix, $body);
    }

    protected function auditLog(): string
    {
        return is_file($this->dir.'/audit.log') ? (string) file_get_contents($this->dir.'/audit.log') : '';
    }

    /**
     * @param  list<LlmResponse|callable>  $script
     */
    protected function model(array $script): FakeLlmProvider
    {
        $this->llm = new FakeLlmProvider($script);
        $this->app->instance(LlmProvider::class, $this->llm);

        return $this->llm;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> The decoded JSON of the HTTP chat response.
     */
    protected function chatProposing(string $tool, array $input, ?User $as = null): array
    {
        $this->model([
            LlmResponse::toolUse([['id' => 'w1', 'name' => $tool, 'input' => $input]]),
            LlmResponse::text('I asked for your confirmation.'),
        ]);

        $response = $this->actingAs($as ?? $this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'Please do it.']]]);
        $response->assertOk();

        return $response->json();
    }
}
