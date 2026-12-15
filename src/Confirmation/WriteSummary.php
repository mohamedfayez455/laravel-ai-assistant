<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

use MohamedFayez\AiAssistant\Tools\ToolDefinition;

/**
 * Deterministic, package-built text for a pending write: title, summary and the
 * list of body fields. Never model text, so the user is shown what the package
 * will really send.
 */
final class WriteSummary
{
    /**
     * `order.update` becomes `Order update`.
     */
    public static function title(string $slug): string
    {
        $words = trim((string) preg_replace('/[\s._-]+/', ' ', $slug));

        return $words === '' ? $slug : ucfirst(strtolower($words));
    }

    /**
     * `PATCH orders/42 — note, status`: the method, the substituted path and the names of the body fields sent.
     *
     * @param  list<string>  $fieldNames
     */
    public static function summary(string $method, string $path, array $fieldNames): string
    {
        return $method.' '.$path.($fieldNames === [] ? '' : ' — '.implode(', ', $fieldNames));
    }

    /**
     * The body fields present in the payload, in the tool's declared order.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{name: string, value: mixed, description: string}>
     */
    public static function fields(ToolDefinition $tool, array $payload): array
    {
        $properties = is_array($tool->inputSchema['properties'] ?? null) ? $tool->inputSchema['properties'] : [];
        $out = [];

        foreach ((array) ($tool->binding['body_params'] ?? []) as $name) {
            if (array_key_exists($name, $payload)) {
                $out[] = [
                    'name' => (string) $name,
                    'value' => $payload[$name],
                    'description' => is_string($properties[$name]['description'] ?? null) ? $properties[$name]['description'] : '',
                ];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{title: string, summary: string, fields: list<array{name: string, value: mixed, description: string}>}
     */
    public static function build(ToolDefinition $tool, string $path, array $payload): array
    {
        $fields = self::fields($tool, $payload);

        return [
            'title' => self::title($tool->slug),
            'summary' => self::summary($tool->binding['method'], $path, array_column($fields, 'name')),
            'fields' => $fields,
        ];
    }
}
