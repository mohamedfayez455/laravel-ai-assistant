<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Ingest;

use MohamedFayez\AiAssistant\Knowledge\Exceptions\DocumentSkipped;

/**
 * An accepted source file (it passed every SourceScanner check). Content is not kept: contents()
 * re-reads it and refuses a file that changed since the scan.
 */
final class SourceFile
{
    public function __construct(
        public string $absolutePath,
        public string $displayPath,
        public string $path,
        public ?string $tenant,
        public string $extension,
        public string $sha256,
        public int $bytes,
        public int $sourceIndex,
    ) {}

    /**
     * UTF-8 text with the BOM dropped and CRLF/CR turned into LF.
     *
     * @throws DocumentSkipped changed_during_scan | unreadable
     */
    public function contents(): string
    {
        $raw = @file_get_contents($this->absolutePath);

        if ($raw === false) {
            throw new DocumentSkipped('unreadable');
        }

        if (! hash_equals($this->sha256, hash('sha256', $raw))) {
            throw new DocumentSkipped('changed_during_scan');
        }

        return self::normalizeText($raw);
    }

    public static function normalizeText(string $raw): string
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        return str_replace(["\r\n", "\r"], "\n", $raw);
    }
}
