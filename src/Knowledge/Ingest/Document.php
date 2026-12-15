<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Ingest;

/**
 * A parsed, sanitised, chunked document ready to be indexed into one partition.
 */
final class Document
{
    /**
     * @param  list<string>  $tags
     * @param  list<string>  $audience  canonical audience tokens
     * @param  list<Chunk>  $chunks
     */
    public function __construct(
        public string $path,
        public ?string $tenant,
        public string $title,
        public array $tags,
        public array $audience,
        public string $sha256,
        public int $bytes,
        public array $chunks,
    ) {}
}
