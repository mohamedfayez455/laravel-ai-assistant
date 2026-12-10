<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review\Exceptions;

/**
 * overrides.json is malformed or breaks a field rule. Always fatal for a
 * publish: ignoring a bad file could silently drop `enabled: false` overrides.
 */
final class InvalidOverrides extends \RuntimeException {}
