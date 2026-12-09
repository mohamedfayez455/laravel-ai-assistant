<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;

/**
 * Looks for existing tests that reference an operation's controller, service or
 * route name. A reference is corroboration that the behaviour is exercised; it
 * is not proof of a specific business rule.
 */
final class TestCoverageAnalyzer implements Analyzer
{
    /** Test directories scanned by default (relative to base path); also fingerprinted by the cache. */
    public const DEFAULT_DIRS = ['tests'];

    /** @var array<string, string>|null  relative path => lowercased contents */
    private ?array $testFiles = null;

    /**
     * @param  list<string>  $testDirs  Directories (relative to base path) to scan.
     */
    public function __construct(private array $testDirs = self::DEFAULT_DIRS) {}

    public function analyze(OperationDraft $draft, AnalysisContext $context): void
    {
        $files = $this->testFiles($context->basePath);

        $needles = $this->needles($draft);

        if ($needles === []) {
            return;
        }

        $matches = [];

        foreach ($files as $relative => $contents) {
            foreach ($needles as $needle) {
                if (str_contains($contents, strtolower($needle))) {
                    $matches[$relative] = true;

                    break;
                }
            }
        }

        if ($matches !== []) {
            $draft->addEvidence(Evidence::strong(
                EvidenceCategory::Test,
                'Referenced by '.count($matches).' test file(s): '.implode(', ', array_keys($matches)).'. (Coverage signal, not rule proof.)',
                array_map(static fn (string $f): Citation => new Citation(file: $f), array_keys($matches)),
            ));

            return;
        }

        $draft->addEvidence(Evidence::unknown(
            EvidenceCategory::Test,
            'No test references found for '.implode(' / ', $needles).'.',
        ));
    }

    /**
     * @return list<string>
     */
    private function needles(OperationDraft $draft): array
    {
        $needles = [];

        foreach ($draft->controllerClasses() as $class) {
            $needles[] = $this->short($class);
        }

        if ($draft->primaryServiceMethod !== null) {
            $needles[] = $this->short(explode('::', $draft->primaryServiceMethod)[0]);
        }

        foreach ($draft->entryPoints as $entry) {
            if ($entry->name !== null) {
                $needles[] = $entry->name;
            }
        }

        return array_values(array_unique(array_filter($needles)));
    }

    /**
     * @return array<string, string>
     */
    private function testFiles(string $basePath): array
    {
        if ($this->testFiles !== null) {
            return $this->testFiles;
        }

        $this->testFiles = [];

        foreach ($this->testDirs as $dir) {
            $absolute = rtrim($basePath, '/').'/'.ltrim($dir, '/');

            if (! is_dir($absolute)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($absolute, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                    $contents = @file_get_contents($file->getPathname());
                    if ($contents !== false) {
                        $relative = str_replace(rtrim($basePath, '/').'/', '', $file->getPathname());
                        $this->testFiles[$relative] = strtolower($contents);
                    }
                }
            }
        }

        return $this->testFiles;
    }

    private function short(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }
}
