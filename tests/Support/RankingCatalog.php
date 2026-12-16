<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Support;

use MohamedFayez\AiAssistant\Tools\ToolDefinition;

/**
 * The 120-tool ranking fixture (tests/Fixtures/Ranking/catalog.json): 60 English tools (`invoice_list` ...) and 60
 * `portal_*` tools with Arabic descriptions. Pure: reads the file every call, keeps nothing.
 */
final class RankingCatalog
{
    /**
     * @return list<ToolDefinition>
     */
    public static function tools(): array
    {
        $rows = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/Ranking/catalog.json'), true, 512, JSON_THROW_ON_ERROR);

        return array_map(static fn (array $row): ToolDefinition => ToolDefinition::fromArray($row), $rows);
    }

    /**
     * A write tool as the ranker sees it (never executed in the unit tests).
     */
    public static function write(string $name, string $description): ToolDefinition
    {
        return new ToolDefinition($name, str_replace('_', '.', $name), $description, [
            'type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false,
        ], [
            'method' => 'POST', 'uri' => '__t/rank/'.$name, 'route_name' => null, 'action' => 'Closure',
            'path_params' => [], 'query_params' => [], 'body_params' => [], 'auth_guards' => [],
        ], null, 'write', true);
    }
}
