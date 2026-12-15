<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Ingest;

/**
 * Display-text sanitising (ADR 0012 §2.1): removes the places hidden instructions usually live
 * (HTML comments, raw HTML, remote images, invisible and bidi characters) before anything is chunked.
 * Pure functions.
 */
final class Sanitizer
{
    public static function sanitize(string $text): string
    {
        // Every format character (\p{Cf}: zero-width, bidi, Unicode Tags, word joiner, soft hyphen, ...),
        // variation selectors and line/paragraph separators. The Arabic-script prefix marks that carry
        // visible text (U+0600-0605, U+06DD, U+070F, U+0890-0891, U+08E2) are kept. ZWNJ/ZWJ (U+200C/D)
        // are stripped too: the tokenizer treats them as separators, not as ignorable, so keeping them
        // would only give hidden payloads a channel; Persian text stays readable without them.
        $text = (string) preg_replace('/(?![\x{0600}-\x{0605}\x{06DD}\x{070F}\x{0890}\x{0891}\x{08E2}])\p{Cf}|[\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}\x{2028}\x{2029}]/u', '', $text);

        // Comments are invisible when rendered but visible to a model. An unclosed one hides the rest.
        $text = (string) preg_replace('/<!--.*?(?:-->|\z)/s', '', $text);
        $text = (string) preg_replace('/!\[([^\]\n]*)\]\([^)\n]*\)/', '$1', $text);
        $text = (string) preg_replace('/<\/?[A-Za-z][^<>]*>/', '', $text);
        $text = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text);
        $text = (string) preg_replace('/[ \t]+\n/', "\n", $text);

        return (string) preg_replace('/\n{4,}/', "\n\n\n", $text);
    }

    /**
     * One line, for titles and tags.
     */
    public static function inline(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::sanitize($text)));
    }
}
