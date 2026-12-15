<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Text;

/**
 * Light stemming, no roots. Arabic: strip one definite-article prefix. Latin: Harman's S-stemmer.
 */
final class LightStemmer
{
    /** Longest first. */
    private const ARABIC_PREFIXES = ['وال', 'بال', 'كال', 'فال', 'لل', 'ال'];

    public static function stem(string $token): string
    {
        if (preg_match('/^\p{Arabic}+$/u', $token) === 1) {
            return self::arabic($token);
        }

        if (strlen($token) >= 4 && preg_match('/^[a-z]+$/D', $token) === 1) {
            return self::latin($token);
        }

        return $token;
    }

    private static function arabic(string $token): string
    {
        $length = mb_strlen($token, 'UTF-8');

        foreach (self::ARABIC_PREFIXES as $prefix) {
            $prefixLength = mb_strlen($prefix, 'UTF-8');

            if (str_starts_with($token, $prefix) && $length - $prefixLength >= 2) {
                return mb_substr($token, $prefixLength, null, 'UTF-8');
            }
        }

        return $token;
    }

    private static function latin(string $token): string
    {
        if (str_ends_with($token, 'ies') && ! str_ends_with($token, 'eies') && ! str_ends_with($token, 'aies')) {
            return substr($token, 0, -3).'y';
        }

        if (str_ends_with($token, 'es') && ! str_ends_with($token, 'aes') && ! str_ends_with($token, 'ees') && ! str_ends_with($token, 'oes')) {
            return substr($token, 0, -1);
        }

        if (str_ends_with($token, 's') && ! str_ends_with($token, 'us') && ! str_ends_with($token, 'ss')) {
            return substr($token, 0, -1);
        }

        return $token;
    }
}
