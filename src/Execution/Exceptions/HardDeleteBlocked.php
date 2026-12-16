<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution\Exceptions;

/**
 * Thrown by the delete sentinel from an `eloquent.deleting` event, so it happens BEFORE any SQL for that model, during the
 * dispatch of a confirmed deletion: the model is not soft-deleting, is being force-deleted, or the signed model class is
 * deleted a second time.
 */
final class HardDeleteBlocked extends \RuntimeException
{
    public function __construct(public string $violation, public string $model)
    {
        parent::__construct('Blocked: '.$violation.' ('.$model.').');
    }
}
