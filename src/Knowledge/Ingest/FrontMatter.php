<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Ingest;

use MohamedFayez\AiAssistant\Knowledge\Exceptions\DocumentSkipped;

/**
 * A restricted YAML subset: `key: scalar`, `key: [a, "b c"]`, `key:` followed by `  - item` lines,
 * `#` comment lines, bare or quoted scalars. Anchors, aliases, tags, block scalars, flow maps and
 * nested maps are rejected. At most 64 lines / 8 KiB between the delimiters.
 */
final class FrontMatter
{
    public const MAX_LINES = 64;

    public const MAX_BYTES = 8192;

    /** Keys the package acts on; any other spelling of them is refused rather than ignored. */
    private const KNOWN_KEYS = ['audience', 'tenant', 'status', 'tags', 'title'];

    /**
     * @return array{meta: array<string, string|list<string>>, body: string}
     *
     * @throws DocumentSkipped invalid_front_matter
     */
    public function parse(string $text): array
    {
        $lines = explode("\n", $text);
        $start = 0;

        // Tolerate a BOM and blank / whitespace-only lines before the opening delimiter.
        if (str_starts_with($lines[0], "\xEF\xBB\xBF")) {
            $lines[0] = substr($lines[0], 3);
        }

        while ($start < count($lines) && preg_match('/^[\s\x{00A0}\x{200B}-\x{200F}\x{FEFF}]*$/u', $lines[$start]) === 1) {
            $start++;
        }

        if ($start >= count($lines) || trim($lines[$start]) !== '---') {
            $this->refuseUnrecognised(implode("\n", $lines));

            return ['meta' => [], 'body' => $text];
        }

        $block = [];
        $closed = null;
        $count = count($lines);

        for ($i = $start + 1; $i < $count; $i++) {
            $trimmed = rtrim($lines[$i]);

            if ($trimmed === '---' || $trimmed === '...') {
                $closed = $i;
                break;
            }

            $block[] = $lines[$i];

            if (count($block) > self::MAX_LINES) {
                throw new DocumentSkipped('invalid_front_matter', 'more than '.self::MAX_LINES.' lines');
            }
        }

        if ($closed === null) {
            throw new DocumentSkipped('invalid_front_matter', 'unclosed block');
        }

        if (strlen(implode("\n", $block)) > self::MAX_BYTES) {
            throw new DocumentSkipped('invalid_front_matter', 'larger than '.self::MAX_BYTES.' bytes');
        }

        return ['meta' => $this->parseBlock($block), 'body' => implode("\n", array_slice($lines, $closed + 1))];
    }

    /**
     * A block of `key: value` lines that ends in `---` but did not start the document (for example it
     * follows an HTML comment) would otherwise become body text and lose its audience / tenant keys.
     * Fail closed: refuse the document instead of indexing it with the defaults.
     *
     * @param  list<string>  $lines
     */
    private function refuseUnrecognised(string $text): void
    {
        // Whatever sits before the block (blank lines, HTML comments) is not metadata; an opening `---`
        // after it is dropped, so a comment-prefixed block is judged like a bare one.
        $rest = (string) preg_replace('/\A(?:\s|<!--.*?-->)*/su', '', $text);
        $lines = explode("\n", $rest);

        if (rtrim($lines[0]) === '---') {
            array_shift($lines);
        }

        $head = [];

        foreach (array_slice($lines, 0, self::MAX_LINES + 8) as $line) {
            if (in_array(rtrim($line), ['---', '...'], true)) {
                if ($this->looksLikeMetadata($head)) {
                    throw new DocumentSkipped('invalid_front_matter', 'a metadata block that is not at the very start of the file');
                }

                return;
            }

            $head[] = $line;
        }
    }

    /**
     * Only `key: value` / `- item` / comment lines, with at least one key the package acts on.
     *
     * @param  list<string>  $lines
     */
    private function looksLikeMetadata(array $lines): bool
    {
        $known = false;

        foreach ($lines as $line) {
            $line = rtrim($line);

            if (trim($line) === '' || ltrim($line)[0] === '#' || preg_match('/^[ \t]+-(?:[ \t]|$)/', $line) === 1) {
                continue;
            }

            if (preg_match('/^([A-Za-z_][A-Za-z0-9_-]*)[ \t]*:(?:[ \t]|$)/', $line, $m) !== 1) {
                return false;
            }

            $known = $known || in_array(strtolower($m[1]), self::KNOWN_KEYS, true);
        }

        return $known;
    }

    /**
     * @param  list<string>  $lines
     * @return array<string, string|list<string>>
     */
    private function parseBlock(array $lines): array
    {
        $meta = [];
        $openList = null;

        foreach ($lines as $line) {
            if (trim($line) === '' || ltrim($line)[0] === '#') {
                continue;
            }

            if (preg_match('/^[ \t]+-(?:[ \t]+(.*))?$/', $line, $m) === 1) {
                if ($openList === null) {
                    throw new DocumentSkipped('invalid_front_matter', 'list item without a key');
                }

                $meta[$openList][] = $this->scalar($m[1] ?? '');

                continue;
            }

            if (preg_match('/^[ \t]/', $line) === 1) {
                throw new DocumentSkipped('invalid_front_matter', 'indented content (nested maps and multi-line scalars are not supported)');
            }

            if (preg_match('/^([A-Za-z_][A-Za-z0-9_-]*)[ \t]*:(?:[ \t]+(.*))?$/', $line, $m) !== 1) {
                throw new DocumentSkipped('invalid_front_matter', 'cannot parse a line');
            }

            $key = $m[1];

            if (in_array(strtolower($key), self::KNOWN_KEYS, true) && $key !== strtolower($key)) {
                throw new DocumentSkipped('invalid_front_matter', 'key "'.$key.'" must be written in lower case');
            }

            $value = trim($m[2] ?? '');

            if (array_key_exists($key, $meta)) {
                throw new DocumentSkipped('invalid_front_matter', 'duplicate key "'.$key.'"');
            }

            $openList = null;

            if ($value === '' || $value[0] === '#') {
                $meta[$key] = [];
                $openList = $key;
            } elseif ($value[0] === '[') {
                $meta[$key] = $this->flowList($value);
            } else {
                $meta[$key] = $this->scalar($value);
            }
        }

        // `key:` with nothing under it is an empty value, not an empty list: keep it as the empty string.
        foreach ($meta as $key => $value) {
            if ($value === []) {
                $meta[$key] = '';
            }
        }

        return $meta;
    }

    /**
     * @return list<string>
     */
    private function flowList(string $value): array
    {
        $value = rtrim($value);

        if (! str_ends_with($value, ']')) {
            throw new DocumentSkipped('invalid_front_matter', 'unterminated list');
        }

        $inner = substr($value, 1, -1);
        $items = [];
        $length = strlen($inner);
        $i = 0;

        while ($i < $length) {
            while ($i < $length && ($inner[$i] === ' ' || $inner[$i] === "\t")) {
                $i++;
            }

            if ($i >= $length) {
                break;
            }

            if ($inner[$i] === '"' || $inner[$i] === "'") {
                $end = $this->closingQuote($inner, $i);
                $items[] = $this->scalar(substr($inner, $i, $end - $i + 1));
                $i = $end + 1;

                while ($i < $length && ($inner[$i] === ' ' || $inner[$i] === "\t")) {
                    $i++;
                }

                if ($i < $length && $inner[$i] !== ',') {
                    throw new DocumentSkipped('invalid_front_matter', 'unexpected text after a quoted item');
                }
            } else {
                $end = strpos($inner, ',', $i);
                $end = $end === false ? $length : $end;
                $raw = trim(substr($inner, $i, $end - $i));

                if ($raw === '') {
                    throw new DocumentSkipped('invalid_front_matter', 'empty list item');
                }

                if (preg_match('/[\[\]{}]/', $raw) === 1) {
                    throw new DocumentSkipped('invalid_front_matter', 'nested collections are not supported');
                }

                $items[] = $this->scalar($raw);
                $i = $end;
            }

            $i++; // the comma
        }

        return $items;
    }

    private function closingQuote(string $text, int $start): int
    {
        $quote = $text[$start];
        $length = strlen($text);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($quote === '"' && $text[$i] === '\\') {
                $i++;

                continue;
            }

            if ($text[$i] === $quote) {
                if ($quote === "'" && ($text[$i + 1] ?? '') === "'") {
                    $i++;

                    continue;
                }

                return $i;
            }
        }

        throw new DocumentSkipped('invalid_front_matter', 'unterminated quote');
    }

    private function scalar(string $raw): string
    {
        $raw = trim($raw);

        if ($raw === '') {
            return '';
        }

        $first = $raw[0];

        if ($first === '"' || $first === "'") {
            if ($this->closingQuote($raw, 0) !== strlen($raw) - 1) {
                // Allow a trailing comment after a closing quote.
                $end = $this->closingQuote($raw, 0);
                $rest = trim(substr($raw, $end + 1));
                if ($rest === '' || $rest[0] !== '#') {
                    throw new DocumentSkipped('invalid_front_matter', 'unexpected text after a quoted value');
                }
                $raw = substr($raw, 0, $end + 1);
            }

            $inner = substr($raw, 1, -1);

            if ($first === "'") {
                return str_replace("''", "'", $inner);
            }

            $decoded = json_decode('"'.$inner.'"');
            if (! is_string($decoded)) {
                throw new DocumentSkipped('invalid_front_matter', 'invalid escape in a quoted value');
            }

            return $decoded;
        }

        if (in_array($first, ['&', '*', '!', '|', '>', '{', '[', '%', '@', '`'], true)) {
            throw new DocumentSkipped('invalid_front_matter', 'unsupported YAML construct "'.$first.'"');
        }

        // A bare scalar ends at ` #` (comment).
        $raw = trim((string) preg_replace('/[ \t]+#.*$/', '', $raw));

        if (preg_match('/:(?:[ \t]|$)/', $raw) === 1) {
            throw new DocumentSkipped('invalid_front_matter', 'nested maps are not supported');
        }

        return $raw;
    }
}
