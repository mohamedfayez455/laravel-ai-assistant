<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review\Exceptions;

/**
 * A review action was refused or failed. The message is safe to show to the user.
 */
final class ReviewRefused extends \RuntimeException {}
