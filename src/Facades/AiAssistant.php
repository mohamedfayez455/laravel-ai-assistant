<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Facades;

use Illuminate\Support\Facades\Facade;
use MohamedFayez\AiAssistant\Assistant;

/**
 * @method static \MohamedFayez\AiAssistant\Chat\ChatResult chat(array $messages, \Illuminate\Contracts\Auth\Authenticatable|\MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext|null $as = null, ?string $guard = null)
 * @method static list<\MohamedFayez\AiAssistant\Tools\ToolDefinition> tools(?\MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext $ctx = null)
 * @method static \MohamedFayez\AiAssistant\Execution\ToolResult execute(string $tool, array $args = [], ?\MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext $ctx = null)
 * @method static \MohamedFayez\AiAssistant\Review\ReviewManager review()
 * @method static \MohamedFayez\AiAssistant\Knowledge\KnowledgeManager knowledge()
 * @method static \MohamedFayez\AiAssistant\Confirmation\ConfirmationManager confirmations()
 * @method static \MohamedFayez\AiAssistant\Guardrails\UsageManager usage()
 *
 * @see Assistant
 */
class AiAssistant extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Assistant::class;
    }
}
