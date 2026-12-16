<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails\Exceptions;

/**
 * A tenant budget is configured and the tenant could not be resolved. Internal: never escapes chat().
 */
final class TenantUnresolved extends \RuntimeException {}
