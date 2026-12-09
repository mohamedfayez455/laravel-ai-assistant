<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution\Exceptions;

/**
 * The tool manifest is missing, unreadable, tampered with or from an unknown
 * schema version. A manifest that fails verification is never used.
 */
final class ManifestInvalid extends \RuntimeException {}
