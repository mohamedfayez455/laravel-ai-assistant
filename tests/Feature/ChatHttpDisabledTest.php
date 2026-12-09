<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use MohamedFayez\AiAssistant\Tests\GatewayShopTestCase;

/**
 * The HTTP endpoint is off by default: there is no route at all.
 */
final class ChatHttpDisabledTest extends GatewayShopTestCase
{
    public function test_the_chat_endpoint_does_not_exist_by_default(): void
    {
        self::assertFalse(config('ai-assistant.http.enabled'));
        self::assertNull($this->app['router']->getRoutes()->getByName('ai-assistant.chat'));

        $this->actingAs($this->alice)->postJson('/ai-assistant/chat', ['messages' => [['role' => 'user', 'content' => 'hi']]])->assertStatus(404);
        $this->postJson('/ai-assistant/chat', [])->assertStatus(404);
    }
}
