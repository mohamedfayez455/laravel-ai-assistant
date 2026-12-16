<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails\Exceptions;

use MohamedFayez\AiAssistant\Guardrails\UsageScope;

/**
 * A reservation would take a scope over its limit. Internal: never escapes chat().
 */
final class BudgetRefused extends \RuntimeException
{
    public function __construct(public UsageScope $scope)
    {
        parent::__construct('The '.$scope->kind.' budget is exhausted.');
    }
}
