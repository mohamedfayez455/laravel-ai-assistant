<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Reporting;

use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;

/**
 * Renders a discovery result as a structured, machine-readable JSON report.
 */
final class JsonReporter
{
    public function render(DiscoveryResult $result): string
    {
        return json_encode(
            $result->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ) ?: '{}';
    }
}
