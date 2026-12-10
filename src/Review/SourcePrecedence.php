<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

/**
 * Field precedence (ADR 0010 §4), highest first:
 *   developer-defined (reserved) > developer-modified (a FRESH override, then
 *   tools.descriptions) > discovered > LLM draft (reserved).
 * Each field comes from the highest layer that sets it.
 */
final class SourcePrecedence
{
    public const DEVELOPER_MODIFIED = 'developer_modified';

    public function name(?Override $fresh): ?string
    {
        return $fresh !== null ? $fresh->name() : null;
    }

    public function description(string $discovered, ?string $config, ?Override $fresh): string
    {
        if ($fresh !== null && $fresh->description() !== null) {
            return $fresh->description();
        }

        return $config ?? $discovered;
    }

    /**
     * Both the override file and the config set a description (the file wins).
     */
    public function configShadowed(?string $config, ?Override $fresh): bool
    {
        return $config !== null && $fresh !== null && $fresh->description() !== null;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function schema(array $schema, ?Override $fresh): array
    {
        if ($fresh === null) {
            return $schema;
        }

        foreach ($fresh->parameters() as $name => $description) {
            if (isset($schema['properties'][$name]) && is_array($schema['properties'][$name])) {
                $schema['properties'][$name]['description'] = $description;
            }
        }

        return $schema;
    }
}
