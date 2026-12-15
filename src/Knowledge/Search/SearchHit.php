<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Search;

/**
 * One ranked chunk. `score`, `chunkId` and `partition` are for the API and audit; they are never
 * sent to the model.
 */
final class SearchHit
{
    public function __construct(
        public string $partition,
        public string $chunkId,
        public float $score,
        public string $source,
        public string $title,
        public string $heading,
        public string $text,
    ) {}
}
