<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Dynamic;

use PHPUnit\Framework\TestCase;

/**
 * Octane rule (ADR 0010/0011): nothing under Dynamic\ keeps static mutable state,
 * and the code stays within PHP 8.0 syntax.
 */
final class DynamicStructureTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function files(): array
    {
        $root = dirname(__DIR__, 3).'/src/Dynamic';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    public function test_no_class_under_dynamic_declares_static_properties(): void
    {
        $files = $this->files();
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $relative = substr($file, strlen(dirname(__DIR__, 3).'/src/'), -4);
            $class = 'MohamedFayez\\AiAssistant\\'.str_replace('/', '\\', $relative);
            $reflection = new \ReflectionClass($class);

            self::assertSame([], $reflection->getStaticProperties(), $class);
        }
    }

    public function test_no_php_81_syntax_in_dynamic_code(): void
    {
        foreach ($this->files() as $file) {
            $source = (string) file_get_contents($file);

            self::assertDoesNotMatchRegularExpression('/\benum\s+\w+/', $source, $file);
            self::assertDoesNotMatchRegularExpression('/\breadonly\b(?!\s*\()/', preg_replace('/\/\*.*?\*\//s', '', $source) ?? '', $file);
            self::assertDoesNotMatchRegularExpression('/\)\s*:\s*never\b/', $source, $file);
            self::assertDoesNotMatchRegularExpression('/\w+\(\.\.\.\)/', $source, $file);
        }
    }
}
