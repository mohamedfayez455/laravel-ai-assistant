<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Ingest;

final class ScanResult
{
    /**
     * @param  list<SourceFile>  $files  accepted, in sorted path order
     * @param  list<array{path: string, reason: string}>  $skipped
     * @param  list<string>  $sources  real paths of the configured sources
     */
    public function __construct(public array $files, public array $skipped, public array $sources) {}
}
