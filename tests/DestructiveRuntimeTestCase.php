<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests;

use Carbon\Carbon;
use Fixtures\GatewayShop\Models\Address;
use Fixtures\GatewayShop\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use MohamedFayez\AiAssistant\Audit\Events\DestructiveBlocked;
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
 * GatewayShop + its destructive routes, the address and note deletions signed off and published with the destructive tier
 * ON (both switches, audit), the HTTP routes enabled, audit records captured (log file and events). Alice is an admin
 * (the host's `ai-assistant.destructive` ability), Bob is not. Origin = app.url = http://localhost.
 */
abstract class DestructiveRuntimeTestCase extends DestructiveGatewayTestCase
{
    protected const ADDRESS = 'shop_destructive.destroy_address';

    protected const NOTE = 'shop_destructive.destroy_note';

    /** @var list<string> */
    protected array $signed = [self::ADDRESS, self::NOTE];

    /** @var array<string, list<object>> */
    protected array $events = [];

    protected FakeLlmProvider $llm;

    /** Does the host's ability admit users? Flipped by tests to revoke it between propose and confirm. */
    protected bool $adminAllowed = true;

    protected Address $aliceAddress;

    protected Address $bobAddress;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('app.url', 'http://localhost');
        $app['config']->set('ai-assistant.http.enabled', true);
        $app['config']->set('ai-assistant.http.middleware', ['web', 'auth']);
        $app['config']->set('ai-assistant.tools.allow_writes', true);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('ai-assistant.audit.enabled', true);
        $app['config']->set('ai-assistant.audit.channel', 'destructive_audit');
        $app['config']->set('logging.channels.destructive_audit', ['driver' => 'single', 'path' => $this->dir.'/audit.log', 'level' => 'debug']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([WriteProposed::class, WriteConfirmed::class, WriteExecuted::class, WriteCancelled::class, WriteExpired::class, WriteRefused::class, DestructiveBlocked::class] as $class) {
            Event::listen($class, function (object $event) use ($class): void {
                $this->events[$class][] = $event;
            });
        }

        $this->alice->forceFill(['is_admin' => true])->save();
        $this->aliceAddress = Address::create(['user_id' => $this->alice->id, 'line1' => '1 Alice Street']);
        $this->bobAddress = Address::create(['user_id' => $this->bob->id, 'line1' => '2 Bob Street']);

        $this->defineAbility();
        $this->publishSignedOff(...$this->signed);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * The host's ability: admins only, and only while $adminAllowed holds.
     */
    protected function defineAbility(): void
    {
        Gate::define('ai-assistant.destructive', fn (User $user): bool => $this->adminAllowed && (bool) $user->is_admin);
    }

    protected function ctx(?User $user = null, string $guard = 'web', array $headers = []): GuardAuthContext
    {
        return GuardAuthContext::for($user ?? $this->alice, $guard, $headers);
    }

    protected function mgr(): ConfirmationManager
    {
        return $this->app->make(ConfirmationManager::class);
    }

    protected function store(): ConfirmationStore
    {
        return $this->app->make(ConfirmationStore::class);
    }

    protected function toolName(string $slug = self::ADDRESS): string
    {
        return $this->toolsBySlug()[$slug]['name'];
    }

    protected function proposeDelete(?Address $address = null, ?string $chatId = null, ?User $as = null, string $slug = self::ADDRESS): PendingConfirmation
    {
        $address ??= $this->aliceAddress;
        $param = $slug === self::NOTE ? 'note' : 'address';

        return $this->mgr()->propose($this->toolName($slug), [$param => $address->id], $this->ctx($as), $chatId);
    }

    /**
     * @return list<object>
     */
    protected function events(string $class): array
    {
        return $this->events[$class] ?? [];
    }

    protected function auditLog(): string
    {
        return is_file($this->dir.'/audit.log') ? (string) file_get_contents($this->dir.'/audit.log') : '';
    }

    /**
     * The audit lines of one kind, decoded (the context JSON at the end of the line).
     *
     * @return list<array<string, mixed>>
     */
    protected function auditLines(string $name): array
    {
        $out = [];
        foreach (explode("\n", $this->auditLog()) as $line) {
            if (str_contains($line, 'ai_assistant.'.$name.' ')) {
                $json = substr($line, (int) strpos($line, '{'));
                $out[] = json_decode(substr($json, 0, (int) strrpos($json, '}') + 1), true) ?: [];
            }
        }

        return $out;
    }

    protected function passwordConfirmedNow(int $secondsAgo = 0): array
    {
        return ['auth.password_confirmed_at' => Carbon::now()->getTimestamp() - $secondsAgo];
    }

    /**
     * @param  array<string, mixed>  $session
     * @param  array<string, string>  $headers
     */
    protected function confirmHttp(string $id, ?User $as = null, array $session = [], array $headers = ['X-Requested-With' => 'XMLHttpRequest'])
    {
        $request = $this->actingAs($as ?? $this->alice);

        return ($session === [] ? $request : $request->withSession($session))->withHeaders($headers)->postJson('http://localhost/ai-assistant/confirmations/'.$id);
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
     * An HTTP chat in which the user says $said and the model asks for the given tool calls.
     *
     * @param  list<array<string, mixed>>  $calls  [name, input]
     * @return array<string, mixed> The decoded JSON of the chat response.
     */
    protected function chat(string $said, array $calls, ?User $as = null): array
    {
        $uses = [];
        foreach ($calls as $i => [$name, $input]) {
            $uses[] = ['id' => 'c'.$i, 'name' => $name, 'input' => $input];
        }

        $this->model([LlmResponse::toolUse($uses), LlmResponse::text('I asked for your confirmation.')]);

        $response = $this->actingAs($as ?? $this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => $said]]]);
        $response->assertOk();

        return $response->json();
    }

    /**
     * Names of the tools the provider was offered in its first request.
     *
     * @return list<string>
     */
    protected function offered(): array
    {
        return array_map(static fn ($t): string => $t->name, $this->llm->requests[0]->tools);
    }
}
