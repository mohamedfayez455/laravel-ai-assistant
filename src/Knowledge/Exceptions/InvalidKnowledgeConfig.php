<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Exceptions;

/**
 * An invalid `knowledge.*` value or an unsafe source path. Never silently replaced by a wider default.
 */
final class InvalidKnowledgeConfig extends \RuntimeException {}
