<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Text;

/**
 * Steps 1-5 of the `kb-tok-1` pipeline (ADR 0012 §2.3): case folding, digit unification, Arabic mark
 * removal and letter normalisation, Latin folding. Pure, needs only ext-mbstring and PCRE (no intl).
 */
final class TextNormalizer
{
    private const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    private const LETTERS = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
        'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي',
        'ی' => 'ي', 'ک' => 'ك',
    ];

    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = strtr($text, self::DIGITS);
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u', '', $text);
        $text = strtr($text, self::LETTERS);
        $text = LatinFold::fold($text);

        return (string) preg_replace('/\p{Mn}/u', '', $text);
    }
}
