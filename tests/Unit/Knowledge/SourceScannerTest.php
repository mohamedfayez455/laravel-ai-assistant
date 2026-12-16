<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Knowledge;

use MohamedFayez\AiAssistant\Knowledge\Exceptions\DocumentSkipped;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\InvalidKnowledgeConfig;
use MohamedFayez\AiAssistant\Knowledge\Ingest\ScanResult;
use MohamedFayez\AiAssistant\Knowledge\Ingest\SourceScanner;
use PHPUnit\Framework\TestCase;

final class SourceScannerTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir().'/ai-kb-scan-'.getmypid().'-'.uniqid('', true);
        is_dir($this->tmp.'/base/docs') || @mkdir($this->tmp.'/base/docs', 0755, true) || is_dir($this->tmp.'/base/docs') || throw new \RuntimeException('mkdir failed');
        is_dir($this->tmp.'/outside') || @mkdir($this->tmp.'/outside', 0755, true) || is_dir($this->tmp.'/outside') || throw new \RuntimeException('mkdir failed');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->tmp));
    }

    private function scanner(?array $paths = null, int $maxFiles = 1000, int $maxBytes = 524288, ?string $index = null): SourceScanner
    {
        return new SourceScanner($paths ?? [$this->tmp.'/base/docs'], ['md', 'markdown', 'txt'], $maxBytes, $maxFiles, $this->tmp.'/base', $index ?? $this->tmp.'/base/storage/index');
    }

    private function put(string $rel, string $content = "# T\n\ntext"): void
    {
        $path = $this->tmp.'/base/docs/'.$rel;
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, $content);
    }

    /**
     * @return array<string, string>
     */
    private function reasons(ScanResult $result): array
    {
        $out = [];
        foreach ($result->skipped as $skip) {
            $out[$skip['path']] = $skip['reason'];
        }

        return $out;
    }

    public function test_every_skip_reason(): void
    {
        $this->put('ok.md');
        $this->put('big.md', str_repeat('x', 600));
        $this->put('binary.md', "text\0binary");
        $this->put('latin1.txt', "caf\xE9");
        $this->put('.hidden.md');
        $this->put('.hiddendir/inside.md');
        $this->put('notes.pdf', 'ignored silently');
        $this->put('tenants/acme/a.md');
        $this->put('tenants/bad..key/b.md');
        $this->put('tenants/loose.md');
        file_put_contents($this->tmp.'/outside/secret.md', '# secret');
        mkdir($this->tmp.'/outside/dir');
        file_put_contents($this->tmp.'/outside/dir/in.md', '# in');
        symlink($this->tmp.'/outside/secret.md', $this->tmp.'/base/docs/link.md');
        symlink($this->tmp.'/outside/dir', $this->tmp.'/base/docs/linkdir');

        $result = $this->scanner(null, 1000, 500)->scan();

        self::assertSame(['ok.md', 'tenants/acme/a.md'], array_map(static fn ($f): string => $f->displayPath, $result->files));
        self::assertSame([
            '.hidden.md' => 'hidden',
            '.hiddendir' => 'hidden',
            'big.md' => 'too_large',
            'binary.md' => 'binary',
            'latin1.txt' => 'not_utf8',
            'link.md' => 'symlink',
            'linkdir' => 'symlink',
            'tenants/bad..key/b.md' => 'invalid_tenant',
            'tenants/loose.md' => 'invalid_tenant',
        ], $this->reasons($result));
    }

    public function test_tenant_layout_and_partition_relative_paths(): void
    {
        $this->put('a.md');
        $this->put('tenants/acme/sub/p.md');

        $files = $this->scanner()->scan()->files;

        self::assertNull($files[0]->tenant);
        self::assertSame('a.md', $files[0]->path);
        self::assertSame('acme', $files[1]->tenant);
        self::assertSame('sub/p.md', $files[1]->path);
        self::assertSame('tenants/acme/sub/p.md', $files[1]->displayPath);
    }

    public function test_depth_limit(): void
    {
        $deep = implode('/', array_fill(0, 12, 'd'));
        $this->put($deep.'/x.md');
        $this->put('d/d/d/d/d/d/d/d/d/d/ok.md');

        $result = $this->scanner()->scan();

        self::assertSame(['d/d/d/d/d/d/d/d/d/d/ok.md'], array_map(static fn ($f): string => $f->displayPath, $result->files));
        self::assertContains('too_deep', array_column($result->skipped, 'reason'));
    }

    public function test_order_is_sorted_and_caps_are_deterministic(): void
    {
        foreach (['c.md', 'a.md', 'b.md', 'd.md'] as $name) {
            $this->put($name);
        }

        $result = $this->scanner(null, 2)->scan();

        self::assertSame(['a.md', 'b.md'], array_map(static fn ($f): string => $f->displayPath, $result->files));
        self::assertSame(['c.md' => 'cap_files', 'd.md' => 'cap_files'], $this->reasons($result));
    }

    public function test_contents_normalises_and_detects_changes(): void
    {
        $this->put('a.md', "\xEF\xBB\xBFline1\r\nline2\rline3");

        $file = $this->scanner()->scan()->files[0];

        self::assertSame("line1\nline2\nline3", $file->contents());

        file_put_contents($file->absolutePath, 'changed');

        $this->expectException(DocumentSkipped::class);
        $file->contents();
    }

    public function test_refuses_unsafe_source_paths(): void
    {
        $this->put('ok.md');

        foreach ([
            'the base path' => $this->tmp.'/base',
            'an ancestor of the base path' => $this->tmp,
            'the filesystem root' => '/',
            'a missing directory' => $this->tmp.'/nope',
        ] as $case => $path) {
            try {
                $this->scanner([$path])->scan();
                self::fail('Expected '.$case.' to be refused.');
            } catch (InvalidKnowledgeConfig) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_refuses_a_source_that_contains_the_index(): void
    {
        $this->expectException(InvalidKnowledgeConfig::class);

        $this->scanner([$this->tmp.'/base/docs'], 1000, 524288, $this->tmp.'/base/docs/index')->scan();
    }

    public function test_an_unrelated_missing_index_directory_is_fine(): void
    {
        $this->put('ok.md');

        self::assertCount(1, $this->scanner(null, 1000, 524288, $this->tmp.'/base/storage/not/yet/created')->scan()->files);
    }
}
