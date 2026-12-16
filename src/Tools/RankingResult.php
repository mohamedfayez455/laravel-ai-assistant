<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

/**
 * The outcome of ToolRanker::rank(): the tools to send (manifest order, built-in last), how many were available and
 * offered, and whether ranking was active.
 */
final class RankingResult
{
    /**
     * @param  list<ToolDefinition|BuiltinTool>  $tools
     */
    public function __construct(
        public array $tools,
        public int $available,
        public int $offered,
        public bool $ranked,
    ) {}
}
