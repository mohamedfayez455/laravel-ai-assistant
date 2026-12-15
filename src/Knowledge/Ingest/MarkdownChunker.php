<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Ingest;

/**
 * Heading-aware chunking (ADR 0012 §2.2). Identified by SIGNATURE: a behaviour change needs a new one.
 */
final class MarkdownChunker
{
    public const SIGNATURE = 'md-1';

    public const SEPARATOR = ' › ';

    private bool $inFence = false;

    private string $fenceChar = '';

    private int $fenceLen = 0;

    public function __construct(private int $chunkChars = 1500) {}

    /**
     * The text of the first level-1 ATX heading outside fenced code, if any.
     */
    public function firstTitle(string $body): ?string
    {
        foreach ($this->headings($body) as $heading) {
            if ($heading['level'] === 1) {
                return $heading['text'];
            }
        }

        return null;
    }

    /**
     * @return list<Chunk> in document order, never empty chunks
     */
    public function chunk(string $title, string $body, bool $plain = false): array
    {
        $sections = $plain ? [['path' => [$title], 'lines' => explode("\n", $body)]] : $this->sections($title, $body);
        $chunks = [];

        foreach ($sections as $section) {
            $text = trim(implode("\n", $section['lines']));

            if ($text === '') {
                continue;
            }

            $heading = implode(self::SEPARATOR, $section['path']);

            foreach ($this->split($text) as $piece) {
                $chunks[] = new Chunk($heading, $piece);
            }
        }

        return $chunks;
    }

    /**
     * @return list<array{level: int, text: string}>
     */
    private function headings(string $body): array
    {
        $this->inFence = false;
        $out = [];

        foreach (explode("\n", $body) as $line) {
            $state = $this->lineState($line);
            if ($state['heading'] !== null) {
                $out[] = $state['heading'];
            }
        }

        $this->inFence = false;

        return $out;
    }

    /**
     * Tracks fenced blocks across successive lines. State is per instance and reset by sections().
     *
     * @return array{heading: ?array{level: int, text: string}}
     */
    private function lineState(string $line): array
    {
        if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m) === 1) {
            $char = $m[1][0];
            $len = strlen($m[1]);

            if (! $this->inFence) {
                $this->inFence = true;
                $this->fenceChar = $char;
                $this->fenceLen = $len;
            } elseif ($char === $this->fenceChar && $len >= $this->fenceLen && preg_match('/^ {0,3}[`~]+\s*$/', $line) === 1) {
                $this->inFence = false;
            }

            return ['heading' => null];
        }

        if ($this->inFence) {
            return ['heading' => null];
        }

        if (preg_match('/^ {0,3}(#{1,6})[ \t]+(.*?)(?:[ \t]+#+)?[ \t]*$/', $line, $m) === 1 && trim($m[2]) !== '') {
            return ['heading' => ['level' => strlen($m[1]), 'text' => trim($m[2])]];
        }

        return ['heading' => null];
    }

    /**
     * @return list<array{path: list<string>, lines: list<string>}>
     */
    private function sections(string $title, string $body): array
    {
        $this->inFence = false;

        $sections = [['path' => [$title], 'lines' => []]];
        $stack = [];
        $seenContent = false;
        $seenHeading = false;

        foreach (explode("\n", $body) as $line) {
            $heading = $this->lineState($line)['heading'];

            if ($heading === null) {
                if (trim($line) !== '') {
                    $seenContent = true;
                }
                $sections[count($sections) - 1]['lines'][] = $line;

                continue;
            }

            $leadingTitle = ! $seenHeading && ! $seenContent && $heading['level'] === 1 && $heading['text'] === $title;
            $seenHeading = true;

            if (! $leadingTitle) {
                while ($stack !== [] && $stack[count($stack) - 1]['level'] >= $heading['level']) {
                    array_pop($stack);
                }
                $stack[] = $heading;
            }

            $sections[] = [
                'path' => array_merge([$title], array_map(static fn (array $h): string => $h['text'], $stack)),
                'lines' => [],
            ];
            $seenContent = true;
        }

        $this->inFence = false;

        return $sections;
    }

    /**
     * @return list<string>
     */
    private function split(string $text): array
    {
        if (mb_strlen($text, 'UTF-8') <= $this->chunkChars) {
            return [$text];
        }

        /** @var list<array{0: string, 1: string}> $pieces text + the joiner that precedes it */
        $pieces = [];

        foreach (preg_split('/\n{2,}/', $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);

            if ($paragraph === '') {
                continue;
            }

            if (mb_strlen($paragraph, 'UTF-8') <= $this->chunkChars) {
                $pieces[] = [$paragraph, "\n\n"];

                continue;
            }

            $first = true;
            foreach (preg_split('/(?<=[.!?؟۔])\s+/u', $paragraph) ?: [] as $sentence) {
                foreach ($this->hardSplit(trim($sentence)) as $part) {
                    $pieces[] = [$part, $first ? "\n\n" : ' '];
                    $first = false;
                }
            }
        }

        $chunks = [];
        $current = '';

        foreach ($pieces as [$piece, $joiner]) {
            if ($piece === '') {
                continue;
            }

            $candidate = $current === '' ? $piece : $current.$joiner.$piece;

            if ($current === '' || mb_strlen($candidate, 'UTF-8') <= $this->chunkChars) {
                $current = $candidate;

                continue;
            }

            $chunks[] = $current;
            $current = $piece;
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * @return list<string>
     */
    private function hardSplit(string $text): array
    {
        $out = [];

        while (mb_strlen($text, 'UTF-8') > $this->chunkChars) {
            $window = mb_substr($text, 0, $this->chunkChars, 'UTF-8');
            $nextIsSpace = preg_match('/^\s/u', mb_substr($text, $this->chunkChars, 1, 'UTF-8')) === 1;
            $cut = $this->chunkChars;

            if (! $nextIsSpace && preg_match('/^(.*\s)\S*$/su', $window, $m) === 1 && trim($m[1]) !== '') {
                $cut = mb_strlen($m[1], 'UTF-8');
            }

            $out[] = trim(mb_substr($text, 0, $cut, 'UTF-8'));
            $text = trim(mb_substr($text, $cut, null, 'UTF-8'));
        }

        if ($text !== '') {
            $out[] = $text;
        }

        return $out;
    }
}
