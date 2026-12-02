<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Support;

use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;

/**
 * Filesystem cache for discovery results, keyed by a content fingerprint of the
 * analyzed files. Enables incremental runs: when nothing changed, the previous
 * result is reused; when any scanned file or route file changes, the fingerprint
 * changes and analysis re-runs.
 *
 * The cached object graph is plain (no AST is retained in the domain model), so
 * it serializes safely.
 */
final class AnalysisCache
{
    public function __construct(private readonly string $cacheDir) {}

    /**
     * Fingerprint the given files (and directories, scanned for *.php) by content.
     *
     * @param  list<string>  $dirs
     * @param  list<string>  $files
     */
    public function fingerprint(array $dirs, array $files): string
    {
        $parts = [];

        foreach ($dirs as $dir) {
            foreach ($this->phpFiles($dir) as $file) {
                $parts[$file] = true;
            }
        }

        foreach ($files as $file) {
            $parts[$file] = true;
        }

        ksort($parts);

        $hash = hash_init('sha256');
        foreach (array_keys($parts) as $file) {
            $contents = is_file($file) ? (string) @file_get_contents($file) : '';
            hash_update($hash, $file.':'.strlen($contents).':'.md5($contents)."\n");
        }

        return hash_final($hash);
    }

    public function load(string $fingerprint): ?DiscoveryResult
    {
        $path = $this->pathFor($fingerprint);

        if (! is_file($path)) {
            return null;
        }

        $data = @file_get_contents($path);
        if ($data === false) {
            return null;
        }

        $result = @unserialize($data, ['allowed_classes' => true]);

        return $result instanceof DiscoveryResult ? $result : null;
    }

    public function store(string $fingerprint, DiscoveryResult $result): void
    {
        if (! is_dir($this->cacheDir) && ! @mkdir($this->cacheDir, 0o755, true) && ! is_dir($this->cacheDir)) {
            return;
        }

        @file_put_contents($this->pathFor($fingerprint), serialize($result));
    }

    private function pathFor(string $fingerprint): string
    {
        return rtrim($this->cacheDir, '/').'/discovery-'.$fingerprint.'.cache';
    }

    /**
     * @return iterable<string>
     */
    private function phpFiles(string $dir): iterable
    {
        if (! is_dir($dir)) {
            return;
        }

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
}
