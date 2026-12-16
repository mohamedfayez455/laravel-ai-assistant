<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails\Exceptions;

/**
 * The counter store is unusable or failed. Internal: never escapes chat().
 */
final class StoreFailure extends \RuntimeException {}
