<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution\Exceptions;

/**
 * Tool arguments do not satisfy the tool's input schema. Raised before
 * anything touches the router.
 */
final class InvalidArguments extends \InvalidArgumentException {}
