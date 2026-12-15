<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Llm;

use MohamedFayez\AiAssistant\Tools\BuiltinTool;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;

final class LlmRequest
{
    /*
     * remainingSeconds: what is left of the chat's wall-clock budget (null = unbounded).
     * Providers must not spend more than this on the call, retries included.
     */

    /**
     * @param  list<Message>  $messages
     * @param  list<ToolDefinition|BuiltinTool>  $tools
     */
    public function __construct(
        public string $system,
        public array $messages,
        public array $tools,
        public int $maxTokens,
        public ?float $remainingSeconds = null,
    ) {}
}
