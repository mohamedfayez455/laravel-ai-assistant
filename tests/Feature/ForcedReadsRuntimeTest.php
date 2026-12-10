<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Support\Facades\Event;
use MohamedFayez\AiAssistant\Audit\Events\ToolExecuted;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Tests\ReviewTestCase;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * A forced read is signed as forced, audited as forced, and `allow_forced_reads`
 * and `tools.exclude` are runtime kill switches that need no republish.
 */
final class ForcedReadsRuntimeTest extends ReviewTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->writeOverrides(['order.everyone' => $this->forceOverride()]);
        self::assertSame(0, $this->publish());
        clearstatcache();
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        return array_map(static fn ($t): string => $t->name, AiAssistant::tools(GuardAuthContext::for($this->alice)));
    }

    public function test_a_forced_tool_is_visible_and_executable_while_allowed_and_audited_as_forced(): void
    {
        $records = [];
        Event::listen(ToolExecuted::class, function (ToolExecuted $e) use (&$records): void {
            $records[] = $e->record;
        });

        self::assertContains('order_everyone', $this->names());
        $forced = $this->execute('order_everyone', [], GuardAuthContext::for($this->alice));
        $normal = $this->execute('order_list', ['status' => 'zzz-secret-value'], GuardAuthContext::for($this->alice));

        self::assertTrue($forced->ok, $forced->status.' '.$forced->message);
        self::assertTrue($records[0]['forced']);
        self::assertFalse($records[1]['forced']);
        self::assertTrue($normal->ok);
        // Argument values are never logged, only the names of the query arguments.
        self::assertStringNotContainsString('zzz-secret-value', (string) json_encode($records));
    }

    public function test_turning_allow_forced_reads_off_hides_and_refuses_the_published_forced_tool_without_republishing(): void
    {
        $bytes = (string) file_get_contents($this->manifestPath());
        config()->set('ai-assistant.tools.allow_forced_reads', false);

        self::assertNotContains('order_everyone', $this->names());
        self::assertContains('order_list', $this->names());

        $result = $this->execute('order_everyone', [], GuardAuthContext::for($this->alice));
        self::assertFalse($result->ok);
        self::assertSame('unknown_tool', $result->status);

        $registry = $this->app->make(ToolRegistry::class);
        self::assertNull($registry->find('order_everyone'));
        self::assertNotNull($registry->manifest()->tool('order_everyone'));
        self::assertSame($bytes, (string) file_get_contents($this->manifestPath()));
    }

    public function test_tools_exclude_beats_a_forced_tool_at_runtime(): void
    {
        config()->set('ai-assistant.tools.exclude', ['order.everyone']);

        self::assertNotContains('order_everyone', $this->names());
        self::assertSame('unknown_tool', $this->execute('order_everyone', [], GuardAuthContext::for($this->alice))->status);
    }
}
