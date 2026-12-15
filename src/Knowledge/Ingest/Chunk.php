<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Ingest;

/**
 * One retrievable piece of a document: its heading path and its display text.
 */
final class Chunk
{
    public function __construct(public string $heading, public string $text) {}
}
