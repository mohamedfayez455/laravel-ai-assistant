<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Dynamic;

use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Tests\TestCase;

final class TracesCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ai-traces-cmd-'.getmypid().'-'.uniqid('', true);

        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $entry) {
            if (! in_array(basename($entry), ['.', '..'], true)) {
                @unlink($entry);
            }
        }
        @rmdir($this->dir);

        parent::tearDown();
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('ai-assistant.dynamic.trace_path', $this->dir);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function traces(string $action, array $options = []): int
    {
        return Artisan::call('ai:traces', ['action' => $action] + $options);
    }

    private function seedTraces(): void
    {
        is_dir($this->dir) || @mkdir($this->dir, 0755, true) || is_dir($this->dir) || throw new \RuntimeException('mkdir failed');
        $header = json_encode(['type' => 'header', 'schema_version' => 1, 'package_version' => 'v1.3.0', 'created_at' => '2026-12-13T10:00:00+00:00',
            'php' => '8.3.4', 'laravel' => '11.9.0', 'env' => 'testing', 'runner' => 'phpunit', 'db' => ['default' => 'testing', 'driver' => 'sqlite', 'test_database' => true]]);
        file_put_contents($this->dir.'/trace-20261213-100000-1-00000001.jsonl', $header."\n");
        file_put_contents($this->dir.'/trace-20261213-100000-2-00000002.jsonl', json_encode(['type' => 'header', 'schema_version' => 99])."\n");
        file_put_contents($this->dir.'/.gitignore', "*\n");
        file_put_contents($this->dir.'/notes.txt', 'keep me');
        file_put_contents($this->dir.'/trace-old.jsonl', 'not a trace file name');
    }

    public function test_status_without_a_directory_succeeds_and_says_nothing_is_recorded(): void
    {
        self::assertSame(0, $this->traces('status'));
        self::assertStringContainsString('nothing recorded yet', Artisan::output());

        self::assertSame(0, $this->traces('status', ['--json' => true]));
        self::assertSame([], json_decode(Artisan::output(), true)['files']);
    }

    public function test_status_lists_accepted_and_rejected_files_with_their_reasons(): void
    {
        $this->seedTraces();

        self::assertSame(0, $this->traces('status'));
        $out = Artisan::output();
        self::assertStringContainsString('trace-20261213-100000-1-00000001.jsonl', $out);
        self::assertStringContainsString('accepted', $out);
        self::assertStringContainsString('rejected', $out);
        self::assertStringContainsString('schema_version', $out);
        self::assertStringNotContainsString('notes.txt', $out);
        self::assertStringNotContainsString('trace-old.jsonl', $out);

        self::assertSame(0, $this->traces('status', ['--json' => true]));
        $json = json_decode(Artisan::output(), true);
        self::assertSame(['accepted', 'rejected'], array_column($json['files'], 'status'));
        self::assertSame('testing', $json['files'][0]['env']);
        self::assertSame('v1.3.0', $json['files'][0]['package_version']);
    }

    public function test_status_honours_the_path_option(): void
    {
        $this->seedTraces();
        $other = $this->dir.'/other';
        mkdir($other);

        self::assertSame(0, $this->traces('status', ['--path' => $other, '--json' => true]));
        self::assertSame([], json_decode(Artisan::output(), true)['files']);
        rmdir($other);
    }

    public function test_clear_needs_confirmation_and_deletes_only_trace_files(): void
    {
        $this->seedTraces();

        self::assertSame(1, $this->traces('clear'), 'declined (non-interactive) confirmation is a refusal');
        self::assertFileExists($this->dir.'/trace-20261213-100000-1-00000001.jsonl');

        self::assertSame(0, $this->traces('clear', ['--yes' => true]));
        self::assertStringContainsString('Deleted 2 trace file(s)', Artisan::output());
        self::assertFileDoesNotExist($this->dir.'/trace-20261213-100000-1-00000001.jsonl');
        self::assertFileDoesNotExist($this->dir.'/trace-20261213-100000-2-00000002.jsonl');
        self::assertFileExists($this->dir.'/notes.txt');
        self::assertFileExists($this->dir.'/.gitignore');
        self::assertFileExists($this->dir.'/trace-old.jsonl');

        self::assertSame(0, $this->traces('clear', ['--yes' => true]));
        self::assertStringContainsString('No trace files to delete', Artisan::output());
    }

    public function test_clear_never_follows_a_symlink(): void
    {
        $this->seedTraces();
        $target = sys_get_temp_dir().'/ai-traces-target-'.getmypid().'-'.uniqid('', true);
        file_put_contents($target, 'precious');
        symlink($target, $this->dir.'/trace-20261213-100000-3-00000003.jsonl');

        self::assertSame(0, $this->traces('clear', ['--yes' => true]));

        self::assertFileExists($target);
        self::assertTrue(is_link($this->dir.'/trace-20261213-100000-3-00000003.jsonl'), 'the link is skipped, not removed');
        @unlink($this->dir.'/trace-20261213-100000-3-00000003.jsonl');
        unlink($target);
    }

    public function test_clear_without_a_directory_and_unknown_actions(): void
    {
        self::assertSame(0, $this->traces('clear', ['--yes' => true]));

        self::assertSame(1, $this->traces('nonsense'));
        self::assertStringContainsString("Unknown action 'nonsense'", Artisan::output());

        config()->set('ai-assistant.dynamic.trace_path', '');
        self::assertSame(1, $this->traces('status'));
    }
}
