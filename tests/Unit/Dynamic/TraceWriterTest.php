<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Dynamic;

use MohamedFayez\AiAssistant\Dynamic\TraceFormat;
use MohamedFayez\AiAssistant\Dynamic\TraceWriter;
use PHPUnit\Framework\TestCase;

final class TraceWriterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ai-writer-'.getmypid().'-'.uniqid('', true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $entry) {
            is_file($entry) && @unlink($entry);
        }
        @rmdir($this->dir);
    }

    /**
     * @return list<string>
     */
    private function lines(TraceWriter $writer): array
    {
        return file($writer->path(), FILE_IGNORE_NEW_LINES) ?: [];
    }

    public function test_file_name_is_deterministic_per_process_and_matches_the_pattern(): void
    {
        $name = TraceFormat::fileName();

        self::assertSame($name, TraceFormat::fileName());
        self::assertTrue(TraceFormat::isFileName($name), $name);
        self::assertStringContainsString('-'.getmypid().'-', $name);
        self::assertFalse(TraceFormat::isFileName('trace-x.jsonl'));
        self::assertFalse(TraceFormat::isFileName('../'.$name));
    }

    public function test_no_file_until_the_first_record_then_header_once_and_appends(): void
    {
        $writer = new TraceWriter($this->dir, 1000000, ['schema_version' => 1, 'env' => 'testing']);
        self::assertFileDoesNotExist($writer->path());

        self::assertTrue($writer->append(['type' => 'request', 'n' => 1]));
        // A second writer in the same process (the next test's application) must not repeat the header.
        $again = new TraceWriter($this->dir, 1000000, ['schema_version' => 1, 'env' => 'testing']);
        self::assertTrue($again->append(['type' => 'request', 'n' => 2]));

        $lines = $this->lines($writer);
        self::assertCount(3, $lines);
        self::assertSame('header', json_decode($lines[0], true)['type']);
        self::assertSame(1, json_decode($lines[0], true)['schema_version']);
        self::assertSame(2, json_decode($lines[2], true)['n']);
        self::assertFileExists($this->dir.'/.gitignore');
    }

    public function test_an_oversize_line_is_not_written(): void
    {
        $writer = new TraceWriter($this->dir, 10000000, []);

        self::assertFalse($writer->append(['type' => 'request', 'blob' => str_repeat('x', TraceFormat::MAX_LINE_BYTES)]));
        self::assertTrue($writer->append(['type' => 'request']));
    }

    public function test_at_the_size_cap_one_truncated_record_is_appended_and_writing_stops(): void
    {
        $writer = new TraceWriter($this->dir, 400, ['schema_version' => 1]);

        $written = 0;
        for ($i = 0; $i < 20; $i++) {
            $written += $writer->append(['type' => 'request', 'pad' => str_repeat('a', 60)]) ? 1 : 0;
        }

        $lines = $this->lines($writer);
        self::assertGreaterThan(0, $written);
        self::assertLessThan(20, $written);
        self::assertSame('{"type":"truncated"}', end($lines));
        self::assertSame(1, count(array_filter($lines, static fn (string $l): bool => $l === '{"type":"truncated"}')));
        self::assertLessThan(400 + 64, filesize($writer->path()));
    }

    public function test_an_unwritable_directory_fails_quietly(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ai-writer-file');
        $writer = new TraceWriter($file.'/sub', 1000, []);

        self::assertFalse($writer->append(['type' => 'request']));
        @unlink((string) $file);
    }

    public function test_it_never_appends_through_a_symlink(): void
    {
        $writer = new TraceWriter($this->dir, 1000000, ['schema_version' => 1]);
        is_dir($this->dir) || @mkdir($this->dir, 0755, true) || is_dir($this->dir) || throw new \RuntimeException('mkdir failed');
        $victim = tempnam(sys_get_temp_dir(), 'ai-writer-victim');
        file_put_contents($victim, "keep\n");

        if (! @symlink($victim, $writer->path())) {
            @unlink((string) $victim);
            self::markTestSkipped('symlinks unavailable');
        }

        self::assertFalse($writer->append(['type' => 'request']));
        self::assertSame("keep\n", file_get_contents($victim));

        // Also when the link appears after the file was created by this writer.
        @unlink($writer->path());
        self::assertTrue($writer->append(['type' => 'request']));
        unlink($writer->path());
        symlink($victim, $writer->path());
        clearstatcache();
        self::assertFalse($writer->append(['type' => 'request']));
        self::assertSame("keep\n", file_get_contents($victim));

        @unlink($writer->path());
        @unlink((string) $victim);
    }
}
