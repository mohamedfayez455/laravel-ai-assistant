<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution\Exceptions;

/**
 * An AuthContext was asked for its user but there is none (guest).
 */
final class NoAuthenticatedUser extends \RuntimeException {}
