<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails\Exceptions;

/**
 * The user has no scalar, non-empty auth identifier, so no per-user counter can be kept for them.
 */
final class UserUnidentified extends \InvalidArgumentException {}
