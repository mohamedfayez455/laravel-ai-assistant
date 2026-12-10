<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

/**
 * Canonical forms for comparison and stable serialisation: keys sorted
 * recursively, lists of named entries sorted by `name`. Pure functions.
 */
final class Canonical
{
    /**
     * @param  mixed  $value
     * @return mixed
     */
    public static function sort($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        $isList = $value === [] || array_keys($value) === range(0, count($value) - 1);
        $out = array_map([self::class, 'sort'], $value);

        if (! $isList) {
            ksort($out);

            return $out;
        }

        $named = $out !== [];
        foreach ($out as $item) {
            if (! is_array($item) || ! isset($item['name']) || ! is_string($item['name'])) {
                $named = false;
                break;
            }
        }

        if ($named) {
            usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        }

        return $out;
    }

    /**
     * @param  mixed  $value
     */
    public static function json($value): string
    {
        return (string) json_encode(self::sort($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
