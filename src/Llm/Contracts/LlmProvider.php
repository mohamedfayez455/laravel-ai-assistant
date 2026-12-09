<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Llm\Contracts;

use MohamedFayez\AiAssistant\Llm\LlmException;
use MohamedFayez\AiAssistant\Llm\LlmRequest;
use MohamedFayez\AiAssistant\Llm\LlmResponse;

interface LlmProvider
{
    /**
     * @throws LlmException
     */
    public function send(LlmRequest $request): LlmResponse;
}
