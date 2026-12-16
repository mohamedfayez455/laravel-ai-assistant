<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Destructive;

use Fixtures\GatewayShop\Models\Address;
use Illuminate\Support\Facades\Gate;
use MohamedFayez\AiAssistant\Chat\Orchestrator;
use MohamedFayez\AiAssistant\Chat\SystemPrompt;
use MohamedFayez\AiAssistant\Confirmation\DestructiveAuthorizer;
use MohamedFayez\AiAssistant\Execution\DeleteSentinel;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Llm\Message;
use MohamedFayez\AiAssistant\Testing\FakeLlmProvider;
use MohamedFayez\AiAssistant\Tests\DestructiveGatewayTestCase;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * ADR 0015 "Versioning and compatibility": with tools.allow_destructive = false (the default) a destructive tool is
 * invisible and nothing of the tier is even touched: no Gate call, no cache call, no listener, the 1.6 prompt.
 */
final class DestructiveOffCompatibilityTest extends DestructiveGatewayTestCase
{
    private const ADDRESS = 'shop_destructive.destroy_address';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('app.url', 'http://localhost');
        $app['config']->set('cache.default', 'array');
    }

    private function ctx(): GuardAuthContext
    {
        return GuardAuthContext::for($this->alice, 'web');
    }

    public function test_with_the_tier_off_a_signed_off_deletion_is_invisible_and_the_tier_is_never_touched(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        $name = $this->toolsBySlug()[self::ADDRESS]['name'];

        // Switch the tier off at runtime (the manifest still holds the tool) and make any use of its machinery blow up.
        config()->set('ai-assistant.tools.allow_destructive', false);
        $this->app->bind(DestructiveAuthorizer::class, fn () => throw new \LogicException('the destructive machinery was built'));
        $gateCalls = 0;
        Gate::define('ai-assistant.destructive', function () use (&$gateCalls): bool {
            $gateCalls++;

            return true;
        });

        $registry = $this->app->make(ToolRegistry::class);
        self::assertNull($registry->find($name));
        self::assertNotContains(self::ADDRESS, array_map(static fn ($t): string => $t->slug, $registry->all()));
        self::assertNotContains(self::ADDRESS, array_map(static fn ($t): string => $t->slug, $registry->forContext($this->ctx())));
        self::assertSame(0, $gateCalls);
    }

    public function test_the_chat_request_is_the_1_6_one_and_no_listener_is_registered(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        config()->set('ai-assistant.tools.allow_destructive', false);

        $llm = new FakeLlmProvider([LlmResponse::text('ok')]);
        $this->app->instance(LlmProvider::class, $llm);
        $this->app->make(Orchestrator::class)->run([Message::user('please delete my address')], $this->ctx());

        $names = array_map(static fn ($t): string => $t->name, $llm->requests[0]->tools);
        self::assertNotContains($this->toolsBySlug()[self::ADDRESS]['name'], $names);
        self::assertSame(SystemPrompt::build(null), $llm->requests[0]->system);
        self::assertStringNotContainsString('delete (archive)', $llm->requests[0]->system);

        $events = $this->app->make('events');
        self::assertFalse($events->hasListeners('eloquent.deleting: '.Address::class));
        self::assertFalse($this->app->make(DeleteSentinel::class)->armed());
    }

    public function test_the_default_install_has_no_destructive_switch_on(): void
    {
        self::assertFalse((bool) config('ai-assistant.tools.allow_destructive'));
        self::assertSame('ai-assistant.destructive', config('ai-assistant.destructive.ability'));
        self::assertSame(900, config('ai-assistant.destructive.password_timeout'));
        self::assertSame(300, config('ai-assistant.destructive.ttl'));
        self::assertSame(1, config('ai-assistant.destructive.max_per_chat'));
        self::assertSame(3, config('ai-assistant.destructive.max_pending_per_user'));
        self::assertSame(10, config('ai-assistant.destructive.confirms_per_hour'));
        self::assertTrue(config('ai-assistant.destructive.log_target_key'));
    }

    public function test_the_published_tools_with_the_switch_off_have_no_destructive_entry(): void
    {
        self::assertSame(0, $this->publish());

        foreach ($this->toolsBySlug() as $tool) {
            self::assertArrayNotHasKey('kind', $tool);
            self::assertNotSame('DELETE', $tool['binding']['method']);
        }
    }
}
