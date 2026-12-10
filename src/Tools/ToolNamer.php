<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

/**
 * Turns operation slugs into provider-safe tool names: [a-zA-Z0-9_-], at most
 * 64 characters, unique (collisions get a numeric suffix: _2, _3...).
 */
final class ToolNamer
{
    public const MAX_LENGTH = 64;

    /**
     * @param  list<string>  $slugs  In publication order; earlier slugs keep the plain name.
     * @param  list<string>  $reserved  Names already taken (developer names); auto names avoid them case-insensitively.
     * @return array<string, string> slug => name
     */
    public function assign(array $slugs, array $reserved = []): array
    {
        $names = [];
        $taken = [];

        foreach ($reserved as $name) {
            $taken[strtolower($name)] = true;
        }

        foreach ($slugs as $slug) {
            $base = $this->sanitize($slug);
            $name = $base;
            $n = 2;

            while (isset($taken[strtolower($name)])) {
                $suffix = '_'.$n++;
                $name = substr($base, 0, self::MAX_LENGTH - strlen($suffix)).$suffix;
            }

            $taken[strtolower($name)] = true;
            $names[$slug] = $name;
        }

        return $names;
    }

    public function sanitize(string $slug): string
    {
        $name = substr((string) preg_replace('/[^a-zA-Z0-9_-]/', '_', $slug), 0, self::MAX_LENGTH);

        return $name === '' ? 'tool' : $name;
    }
}
