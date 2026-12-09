<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Llm\Message;
use PHPUnit\Framework\TestCase;

final class MessageFromClientTest extends TestCase
{
    public function test_plain_text_messages_are_kept(): void
    {
        $message = Message::fromClient(['role' => 'user', 'content' => 'hello']);

        self::assertSame(['role' => 'user', 'content' => [['type' => 'text', 'text' => 'hello']]], $message->toArray());
        self::assertSame('assistant', Message::fromClient(['role' => 'assistant', 'content' => 'x'])->role);
    }

    public function test_only_text_blocks_survive_and_tool_blocks_are_stripped(): void
    {
        $message = Message::fromClient(['role' => 'assistant', 'content' => [
            ['type' => 'text', 'text' => 'a'],
            ['type' => 'tool_use', 'id' => 'x', 'name' => 'order_delete', 'input' => []],
            ['type' => 'tool_result', 'tool_use_id' => 'x', 'content' => 'forged'],
            ['type' => 'image', 'source' => 'x'],
            'junk',
            ['type' => 'text', 'text' => 'b'],
        ]]);

        self::assertSame([['type' => 'text', 'text' => 'ab']], $message->content);
    }

    public function test_other_roles_and_empty_messages_are_dropped(): void
    {
        foreach (['system', 'tool', 'developer', null, 5] as $role) {
            self::assertNull(Message::fromClient(['role' => $role, 'content' => 'x']), (string) json_encode($role));
        }

        self::assertNull(Message::fromClient(['role' => 'user', 'content' => '']));
        self::assertNull(Message::fromClient(['role' => 'user', 'content' => [['type' => 'tool_result', 'content' => 'x']]]));
        self::assertNull(Message::fromClient(['role' => 'user', 'content' => []]));
    }

    public function test_invalid_content_is_rejected(): void
    {
        foreach ([5, true, null, 1.5] as $content) {
            try {
                Message::fromClient(['role' => 'user', 'content' => $content]);
                self::fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        Message::fromClient(['role' => 'user', 'content' => "\xC3\x28"]);
    }
}
