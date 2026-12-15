<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Index;

use MohamedFayez\AiAssistant\Support\AtomicFile;

/**
 * `catalog.json`: unsigned and informational. Never read to make a decision at runtime.
 */
final class Catalog
{
    public const FILE = 'catalog.json';

    public function __construct(private string $directory) {}

    public function path(): string
    {
        return rtrim($this->directory, '/').'/'.self::FILE;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function write(array $data): bool
    {
        return AtomicFile::put($this->path(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        $json = is_file($this->path()) ? @file_get_contents($this->path()) : false;
        $data = $json === false ? null : json_decode($json, true);

        return is_array($data) ? $data : null;
    }

    public function delete(): bool
    {
        return ! is_file($this->path()) || @unlink($this->path());
    }
}
