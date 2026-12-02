<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis;

use MohamedFayez\AiAssistant\Analysis\Parser\FileParser;
use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;

/**
 * An index of every class/enum under the configured scan paths, parsed once.
 * Analyzers query it by fully-qualified name; it never autoloads or executes
 * host code.
 */
final class CodebaseIndex
{
    /** @var array<string, ParsedClass> */
    private array $byFqcn = [];

    private function __construct() {}

    /**
     * @param  list<string>  $scanPaths  Absolute directories to scan.
     */
    public static function build(string $basePath, array $scanPaths, ?FileParser $parser = null): self
    {
        $parser ??= new FileParser;
        $index = new self;

        foreach ($scanPaths as $dir) {
            $absoluteDir = self::isAbsolute($dir) ? $dir : rtrim($basePath, '/').'/'.ltrim($dir, '/');

            if (! is_dir($absoluteDir)) {
                continue;
            }

            foreach (self::phpFiles($absoluteDir) as $absolutePath) {
                $relative = self::relative($basePath, $absolutePath);

                foreach ($parser->parseFile($absolutePath, $relative) as $class) {
                    // First declaration wins (deterministic); duplicates are rare.
                    $index->byFqcn[$class->fqcn] ??= $class;
                }
            }
        }

        return $index;
    }

    public function find(string $fqcn): ?ParsedClass
    {
        return $this->byFqcn[ltrim($fqcn, '\\')] ?? null;
    }

    public function has(string $fqcn): bool
    {
        return isset($this->byFqcn[ltrim($fqcn, '\\')]);
    }

    /**
     * @return list<ParsedClass>
     */
    public function all(): array
    {
        return array_values($this->byFqcn);
    }

    /**
     * Walk the parsed parent chain (only as far as classes we indexed) looking
     * for an ancestor whose FQCN contains any of the given needles.
     *
     * @param  list<string>  $ancestorNeedles
     */
    public function extendsAnyOf(string $fqcn, array $ancestorNeedles): bool
    {
        $seen = [];
        $current = $this->find($fqcn);

        while ($current !== null && ! isset($seen[$current->fqcn])) {
            $seen[$current->fqcn] = true;

            foreach ($ancestorNeedles as $needle) {
                if ($current->extends !== null && str_contains($current->extends, $needle)) {
                    return true;
                }
            }

            $current = $current->extends !== null ? $this->find($current->extends) : null;
        }

        return false;
    }

    public function count(): int
    {
        return count($this->byFqcn);
    }

    /**
     * @return iterable<string>
     */
    private static function phpFiles(string $dir): iterable
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                yield $file->getPathname();
            }
        }
    }

    private static function relative(string $basePath, string $absolutePath): string
    {
        $basePath = rtrim($basePath, '/').'/';

        return str_starts_with($absolutePath, $basePath)
            ? substr($absolutePath, strlen($basePath))
            : $absolutePath;
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
