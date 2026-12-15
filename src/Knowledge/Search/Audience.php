<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Search;

/**
 * Audience tokens (ADR 0012 §3.4): `public`, `users`, `guard:<name>`, `ability:<name>`, with aliases.
 * Pure functions: parsing and canonicalisation only; evaluation lives in AudienceFilter.
 */
final class Audience
{
    public const PUBLIC = 'public';

    public const USERS = 'users';

    private const ALIASES = [
        'public' => self::PUBLIC, 'guest' => self::PUBLIC, 'all' => self::PUBLIC,
        'users' => self::USERS, 'user' => self::USERS, 'authenticated' => self::USERS,
    ];

    /**
     * Canonical, de-duplicated, sorted tokens.
     *
     * @param  string|list<string>  $tokens
     * @return list<string>
     *
     * @throws \InvalidArgumentException on an empty list or an unknown token
     */
    public static function normalize(array|string $tokens): array
    {
        $tokens = is_array($tokens) ? $tokens : [$tokens];
        $out = [];

        foreach ($tokens as $token) {
            $out[self::canonical((string) $token)] = true;
        }

        if ($out === []) {
            throw new \InvalidArgumentException('An audience needs at least one token.');
        }

        $list = array_map('strval', array_keys($out));
        sort($list, SORT_STRING);

        return $list;
    }

    /**
     * @param  list<string>  $tokens  canonical tokens
     * @return list<string>
     */
    public static function abilities(array $tokens): array
    {
        $out = [];

        foreach ($tokens as $token) {
            if (str_starts_with($token, 'ability:')) {
                $out[] = substr($token, 8);
            }
        }

        return $out;
    }

    private static function canonical(string $token): string
    {
        $token = trim($token);
        $lower = strtolower($token);

        if (isset(self::ALIASES[$lower])) {
            return self::ALIASES[$lower];
        }

        foreach (['guard', 'ability'] as $kind) {
            $prefix = $kind.':';

            if (str_starts_with($lower, $prefix)) {
                $name = substr($token, strlen($prefix));

                if (preg_match('/^[A-Za-z0-9_.*:-]{1,100}$/D', $name) === 1) {
                    return $prefix.$name;
                }
            }
        }

        throw new \InvalidArgumentException('Unknown audience token "'.mb_substr($token, 0, 60).'".');
    }
}
