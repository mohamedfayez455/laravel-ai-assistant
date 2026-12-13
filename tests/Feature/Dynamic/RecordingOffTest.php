<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Dynamic;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use MohamedFayez\AiAssistant\Tests\Concerns\RunsOrderScenario;
use MohamedFayez\AiAssistant\Tests\GatewayShopTestCase;

/**
 * Default configuration: recording is off, nothing is registered, nothing is written;
 * and the observable outcome is the baseline the recording tests compare against.
 */
final class RecordingOffTest extends GatewayShopTestCase
{
    use RunsOrderScenario;

    public function test_default_config_is_off(): void
    {
        self::assertFalse(config('ai-assistant.dynamic.record'));
        self::assertTrue(config('ai-assistant.dynamic.ingest'));
        self::assertSame(['testing'], config('ai-assistant.dynamic.environments'));
    }

    public function test_no_listeners_and_no_files_by_default(): void
    {
        $events = $this->app['events'];
        self::assertFalse($events->hasListeners(QueryExecuted::class));
        self::assertFalse($events->hasListeners(RequestHandled::class));
        self::assertFalse($events->hasListeners('*'));

        $this->runOrderScenario();

        self::assertSame([], glob(storage_path('ai-assistant/traces/trace-*.jsonl')) ?: []);
        self::assertDirectoryDoesNotExist(config('ai-assistant.dynamic.trace_path').'/never');
    }

    public function test_baseline_outcome(): void
    {
        self::assertSame($this->expectedOrderScenario(), $this->runOrderScenario());
    }
}
