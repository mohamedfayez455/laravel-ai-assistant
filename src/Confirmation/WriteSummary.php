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

    /**
     * Title, summary and the one `target` field of a pending DELETION, built by the package from the bound model, the key
     * and (when the host bound a DestructiveTargetLabeler) the label of the loaded record: `Delete address`,
     * `DELETE shop/addresses/42 — archive Address "Home - 12 Main St"` and the field `target = Address #42 — Home - 12 Main St`.
     * The model never supplies any of it.
     *
     * @return array{title: string, summary: string, fields: list<array{name: string, value: mixed, description: string}>}
     */
    public static function destructive(ToolDefinition $tool, string $path, ?string $key = null, ?string $label = null): array
    {
        $model = PendingConfirmation::shortName((string) ($tool->binding['soft_delete']['model'] ?? ''));
        $words = strtolower(trim((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|[\s._-]+/', ' ', $model)));
        $name = $model === '' ? 'record' : $model;

        return [
            'title' => 'Delete '.($words === '' ? 'record' : $words),
            'summary' => $tool->binding['method'].' '.$path.' — archive '.$name.($label === null ? '' : ' "'.$label.'"'),
            'fields' => $key === null ? [] : [[
                'name' => 'target',
                'value' => $name.' #'.$key.($label === null ? '' : ' — '.$label),
                'description' => 'The record that will be archived',
            ]],
        ];
    }

    /**
     * The summary of a deletion without its key or label (event views when `destructive.log_target_key` is off).
     */
    public static function destructiveRedacted(string $method, string $modelClass): string
    {
        $model = PendingConfirmation::shortName($modelClass);

        return $method.' — archive '.($model === '' ? 'record' : $model);
    }
}
