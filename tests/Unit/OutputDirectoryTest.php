<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Support\OutputDirectory;
use PHPUnit\Framework\TestCase;

final class OutputDirectoryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/ai-outdir-'.getmypid().'-'.uniqid('', true);
    }

    protected function tearDown(): void
    {
        foreach (['a/b/.gitignore', 'c/.gitignore'] as $f) {
            @unlink($this->root.'/'.$f);
        }
        @rmdir($this->root.'/a/b');
        @rmdir($this->root.'/a');
        @rmdir($this->root.'/c');
        @rmdir($this->root);
        parent::tearDown();
    }

    public function test_created_directory_is_git_ignored(): void
    {
        $dir = $this->root.'/a/b';

        self::assertTrue(OutputDirectory::ensure($dir));
        self::assertDirectoryExists($dir);
        self::assertSame("*\n", file_get_contents($dir.'/.gitignore'));
    }

    public function test_no_gitignore_when_not_requested(): void
    {
        $dir = $this->root.'/c';

        self::assertTrue(OutputDirectory::ensure($dir, false));
        self::assertFileDoesNotExist($dir.'/.gitignore');
    }
}
