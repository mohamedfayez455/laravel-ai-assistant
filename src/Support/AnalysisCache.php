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
    /**
     * Bump whenever the serialized domain model or the analysis output changes,
     * so a package upgrade never reuses a cache written by an older version
     * (v0.1.0 serialized native enums, for example).
     */
    public const SCHEMA = 4;

    public function __construct(private string $cacheDir) {}

    /**
     * Fingerprint the given files (and directories, scanned for *.php) by content.
     *
     * @param  list<string>  $dirs
     * @param  list<string>  $files
     * @param  string  $salt  Run options that change the result (e.g. route source).
     */
    public function fingerprint(array $dirs, array $files, string $salt = ''): string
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
        hash_update($hash, 'schema:'.self::SCHEMA."\n");
        hash_update($hash, 'salt:'.$salt."\n");
        foreach (array_keys($parts) as $file) {
            // Streamed (trace files can be large); same value as strlen/md5 of the contents.
            $readable = is_file($file) && is_readable($file);
            $size = $readable ? (int) @filesize($file) : 0;
            $md5 = $readable ? (@md5_file($file) ?: md5('')) : md5('');
            hash_update($hash, $file.':'.$size.':'.$md5."\n");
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
        if (! OutputDirectory::ensure($this->cacheDir)) {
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
