<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Dynamic;

use Illuminate\Database\Events\QueryExecuted;
use MohamedFayez\AiAssistant\AiAssistantServiceProvider;
use MohamedFayez\AiAssistant\Dynamic\Recording\RecordingGuard;
use MohamedFayez\AiAssistant\Tests\TestCase;

final class RecordingGuardTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ai-guard-'.getmypid().'-'.uniqid('', true);

        parent::setUp();

        $config = $this->app['config'];
        $config->set('ai-assistant.dynamic.record', true);
        $config->set('ai-assistant.dynamic.trace_path', $this->dir);
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $entry) {
            is_file($entry) && @unlink($entry);
        }
        @rmdir($this->dir);

        parent::tearDown();
    }

    private function refusal(): ?string
    {
        return (new RecordingGuard)->refusal($this->app);
    }

    private function connection(string $name, array $config): void
    {
        $this->app['config']->set('database.connections.'.$name, $config);
        $this->app['config']->set('database.default', $name);
    }

    private function bootRecorder(): void
    {
        (new AiAssistantServiceProvider($this->app))->boot();
    }

    public function test_all_checks_pass_in_a_testing_phpunit_run_on_sqlite(): void
    {
        self::assertNull($this->refusal());
    }

    public function test_it_is_off_by_default(): void
    {
        $this->app['config']->set('ai-assistant.dynamic.record', false);

        self::assertStringContainsString('dynamic.record', (string) $this->refusal());
    }

    public function test_production_never_records_even_when_listed(): void
    {
        $this->app['env'] = 'production';
        self::assertStringContainsString("'production'", (string) $this->refusal());

        $this->app['config']->set('ai-assistant.dynamic.environments', ['testing', 'production']);
        self::assertStringContainsString("'production'", (string) $this->refusal());
    }

    public function test_local_must_be_listed(): void
    {
        $this->app['env'] = 'local';
        self::assertStringContainsString("'local'", (string) $this->refusal());

        $this->app['config']->set('ai-assistant.dynamic.environments', ['testing', 'local']);
        self::assertNull($this->refusal());
    }

    public function test_a_web_request_can_never_record(): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $property->setAccessible(true);
        $property->setValue($this->app, false);

        self::assertStringContainsString('PHPUnit', (string) $this->refusal());
    }

    public function test_a_non_test_database_is_refused(): void
    {
        $this->connection('mysql', ['driver' => 'mysql', 'database' => 'shop']);

        self::assertStringContainsString("'mysql' is not a test database", (string) $this->refusal());
    }

    public function test_test_databases_are_recognized_by_name_driver_or_allow_list(): void
    {
        $guard = new RecordingGuard;
        $this->connection('mysql', ['driver' => 'mysql', 'database' => 'shop_test']);
        self::assertTrue($guard->isTestConnection($this->app, 'mysql'));

        foreach (['testing', 'shop_testing', 'test-shop', 'test'] as $name) {
            $this->connection('mysql', ['driver' => 'mysql', 'database' => $name]);
            self::assertTrue($guard->isTestConnection($this->app, 'mysql'), $name);
        }
        foreach (['shop', 'latest', 'attestation', 'contest_prod'] as $name) {
            $this->connection('mysql', ['driver' => 'mysql', 'database' => $name]);
            self::assertFalse($guard->isTestConnection($this->app, 'mysql'), $name);
        }

        $this->app['config']->set('ai-assistant.dynamic.allowed_connections', ['mysql']);
        self::assertTrue($guard->isTestConnection($this->app, 'mysql'), 'allowed_connections is the explicit override');
        self::assertFalse($guard->isTestConnection($this->app, 'missing'));
        self::assertTrue($guard->isTestConnection($this->app, 'testing'));
    }

    public function test_an_unwritable_trace_directory_is_refused(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ai-guard-file');
        $this->app['config']->set('ai-assistant.dynamic.trace_path', $file.'/sub');

        self::assertStringContainsString('not writable', (string) $this->refusal());
        @unlink((string) $file);
    }

    public function test_boot_registers_the_recorder_only_when_every_check_passes(): void
    {
        $events = $this->app['events'];
        self::assertFalse($events->hasListeners(QueryExecuted::class));

        $this->app['env'] = 'production';
        $this->bootRecorder();
        self::assertFalse($events->hasListeners(QueryExecuted::class), 'production must not record');

        $this->app['env'] = 'testing';
        $this->connection('mysql', ['driver' => 'mysql', 'database' => 'shop']);
        $this->bootRecorder();
        self::assertFalse($events->hasListeners(QueryExecuted::class), 'a non-test database must not record');
        self::assertDirectoryDoesNotExist($this->dir);

        $this->connection('testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        $this->bootRecorder();
        self::assertTrue($events->hasListeners(QueryExecuted::class));
    }

    public function test_a_broken_config_never_breaks_boot(): void
    {
        $this->app['config']->set('ai-assistant.dynamic', 'not-an-array');

        $this->bootRecorder();

        $this->addToAssertionCount(1);
    }

    public function test_sqlite_counts_only_in_memory_or_with_a_whole_word_test_segment(): void
    {
        $guard = new RecordingGuard;
        $cases = [
            ':memory:' => true,
            '/srv/app/database/testing.sqlite' => true,
            '/srv/app/test/db.sqlite' => true,
            '/srv/app/tests/db.sqlite' => false,
            'database/test.sqlite' => true,
            '/srv/app/database/database.sqlite' => false,
            '/srv/app/storage/app.sqlite' => false,
            '/srv/app/database/latest.sqlite' => false,
            '/srv/prod/tests/testing.sqlite' => false,
        ];
        foreach ($cases as $database => $expected) {
            $this->connection('lite', ['driver' => 'sqlite', 'database' => $database]);
            self::assertSame($expected, $guard->isTestConnection($this->app, 'lite'), $database);
        }
    }

    public function test_a_name_with_a_prod_or_live_token_is_never_a_test_database(): void
    {
        $guard = new RecordingGuard;
        foreach (['shop_test_prod', 'live-test', 'test.production', 'production_testing'] as $name) {
            $this->connection('mysql', ['driver' => 'mysql', 'database' => $name]);
            self::assertFalse($guard->isTestConnection($this->app, 'mysql'), $name);
        }
        foreach (['shop_test', 'testing', 'delivery_test'] as $name) {
            $this->connection('mysql', ['driver' => 'mysql', 'database' => $name]);
            self::assertTrue($guard->isTestConnection($this->app, 'mysql'), $name);
        }
    }
}
