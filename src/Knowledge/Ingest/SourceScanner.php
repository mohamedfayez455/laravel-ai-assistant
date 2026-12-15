<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Ingest;

use MohamedFayez\AiAssistant\Knowledge\Exceptions\InvalidKnowledgeConfig;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;

/**
 * Finds the documents to index (ADR 0012 §1): never follows symlinks, never leaves a source, skips
 * hidden, oversized, binary and non-UTF-8 files, and is deterministic (sorted, capped).
 */
final class SourceScanner
{
    public const MAX_DEPTH = 10;

    public const TENANTS_DIR = 'tenants';

    /**
     * @param  list<string>  $paths
     * @param  list<string>  $extensions
     */
    public function __construct(
        private array $paths,
        private array $extensions,
        private int $maxFileBytes,
        private int $maxFiles,
        private string $basePath,
        private string $indexPath,
    ) {}

    /**
     * The real path of every configured source.
     *
     * @return list<string>
     *
     * @throws InvalidKnowledgeConfig a missing directory, the application base path or an ancestor of
     *                                it, or a directory that contains the index
     */
    public function sources(): array
    {
        $base = $this->resolve($this->basePath);
        $index = $this->resolve($this->indexPath);
        $out = [];

        foreach ($this->paths as $path) {
            $real = is_string($path) && $path !== '' ? realpath($path) : false;

            if ($real === false || ! is_dir($real)) {
                throw new InvalidKnowledgeConfig('Knowledge path is not an existing directory: '.(is_string($path) ? $path : '(not a string)'));
            }

            $real = rtrim($real, '/');

            if ($real === '' || $real === $base || str_starts_with($base.'/', $real.'/')) {
                throw new InvalidKnowledgeConfig('Knowledge path "'.$path.'" is the application base path or one of its ancestors: it would index the whole project.');
            }

            if ($real === $index || str_starts_with($index.'/', $real.'/')) {
                throw new InvalidKnowledgeConfig('Knowledge path "'.$path.'" contains the index path: it would index the index.');
            }

            $out[] = $real;
        }

        return $out;
    }

    /**
     * @throws InvalidKnowledgeConfig
     */
    public function scan(): ScanResult
    {
        $sources = $this->sources();
        $skipped = [];
        $candidates = [];

        foreach ($sources as $i => $source) {
            $this->walk($source, $source, '', 0, $i, $candidates, $skipped);
        }

        usort($candidates, static fn (array $a, array $b): int => strcmp($a['rel'], $b['rel']) ?: $a['source'] <=> $b['source']);

        $files = [];

        foreach ($candidates as $c) {
            if (count($files) >= $this->maxFiles) {
                $skipped[] = ['path' => $c['rel'], 'reason' => 'cap_files'];

                continue;
            }

            $file = $this->accept($c, $sources[$c['source']], $skipped);
            if ($file !== null) {
                $files[] = $file;
            }
        }

        usort($skipped, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']) ?: strcmp($a['reason'], $b['reason']));

        return new ScanResult($files, $skipped, $sources);
    }

    /**
     * @param  list<array{rel: string, abs: string, source: int, ext: string}>  $candidates
     * @param  list<array{path: string, reason: string}>  $skipped
     */
    private function walk(string $source, string $dir, string $rel, int $depth, int $sourceIndex, array &$candidates, array &$skipped): void
    {
        $entries = @scandir($dir);

        if ($entries === false) {
            return;
        }

        sort($entries, SORT_STRING);

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $entryRel = $rel === '' ? $entry : $rel.'/'.$entry;
            $abs = $dir.'/'.$entry;

            if ($entry[0] === '.') {
                $skipped[] = ['path' => $entryRel, 'reason' => 'hidden'];

                continue;
            }

            if (is_link($abs)) {
                $skipped[] = ['path' => $entryRel, 'reason' => 'symlink'];

                continue;
            }

            if (is_dir($abs)) {
                if ($depth >= self::MAX_DEPTH) {
                    $skipped[] = ['path' => $entryRel, 'reason' => 'too_deep'];

                    continue;
                }

                $this->walk($source, $abs, $entryRel, $depth + 1, $sourceIndex, $candidates, $skipped);

                continue;
            }

            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));

            if (! is_file($abs) || ! in_array($ext, $this->extensions, true)) {
                continue;
            }

            $candidates[] = ['rel' => $entryRel, 'abs' => $abs, 'source' => $sourceIndex, 'ext' => $ext];
        }
    }

    /**
     * @param  array{rel: string, abs: string, source: int, ext: string}  $c
     * @param  list<array{path: string, reason: string}>  $skipped
     */
    private function accept(array $c, string $source, array &$skipped): ?SourceFile
    {
        $rel = $c['rel'];
        $segments = explode('/', $rel);
        $tenant = null;
        $path = $rel;

        // Any spelling of the reserved name is reserved: `Tenants/acme/x.md` must never become shared.
        if (strtolower($segments[0]) === self::TENANTS_DIR) {
            if ($segments[0] !== self::TENANTS_DIR || count($segments) < 3 || ! TenantKey::isValid($segments[1])) {
                $skipped[] = ['path' => $rel, 'reason' => 'invalid_tenant'];

                return null;
            }

            $tenant = $segments[1];
            $path = implode('/', array_slice($segments, 2));
        }

        $real = realpath($c['abs']);

        if ($real === false || ! str_starts_with($real, $source.'/')) {
            $skipped[] = ['path' => $rel, 'reason' => 'outside_source'];

            return null;
        }

        $size = @filesize($c['abs']);

        if ($size === false) {
            $skipped[] = ['path' => $rel, 'reason' => 'unreadable'];

            return null;
        }

        if ($size > $this->maxFileBytes) {
            $skipped[] = ['path' => $rel, 'reason' => 'too_large'];

            return null;
        }

        $raw = @file_get_contents($c['abs']);

        if ($raw === false) {
            $skipped[] = ['path' => $rel, 'reason' => 'unreadable'];

            return null;
        }

        if (str_contains($raw, "\0")) {
            $skipped[] = ['path' => $rel, 'reason' => 'binary'];

            return null;
        }

        if (! mb_check_encoding($raw, 'UTF-8')) {
            $skipped[] = ['path' => $rel, 'reason' => 'not_utf8'];

            return null;
        }

        return new SourceFile($c['abs'], $rel, $path, $tenant, $c['ext'], hash('sha256', $raw), strlen($raw), $c['source']);
    }

    /**
     * realpath() of the deepest existing ancestor plus the remaining segments, for paths that
     * do not exist yet (the index directory).
     */
    private function resolve(string $path): string
    {
        $path = rtrim($path, '/');
        $tail = [];

        while ($path !== '' && ($real = realpath($path)) === false) {
            $tail[] = basename($path);
            $parent = dirname($path);
            if ($parent === $path) {
                break;
            }
            $path = $parent;
        }

        $real = $path === '' ? '' : (realpath($path) ?: $path);

        return rtrim($real.($tail === [] ? '' : '/'.implode('/', array_reverse($tail))), '/');
    }
}
