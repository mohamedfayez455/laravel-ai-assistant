<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution\Exceptions;

/**
 * The sub-request would run a different route than the one the tool is bound to.
 */
final class RouteMismatch extends \RuntimeException {}
