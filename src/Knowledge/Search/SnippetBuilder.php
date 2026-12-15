<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Search;

use MohamedFayez\AiAssistant\Knowledge\Text\Tokenizer;

/**
 * Picks the part of a chunk to show: from the paragraph with the most query words, up to a cap,
 * cut at whitespace with an ellipsis. Deterministic.
 */
final class SnippetBuilder
{
    public function __construct(private Tokenizer $tokenizer, private int $snippetChars) {}

    /**
     * @param  list<string>  $queryTerms  unique, already tokenised
     */
    public function build(string $text, array $queryTerms): string
    {
        if (mb_strlen($text, 'UTF-8') <= $this->snippetChars) {
            return $text;
        }

        $paragraphs = preg_split('/\n{2,}/', $text) ?: [$text];
        $wanted = array_flip($queryTerms);
        $best = 0;
        $bestScore = -1;

        foreach ($paragraphs as $i => $paragraph) {
            $present = [];
            foreach ($this->tokenizer->tokenize($paragraph) as $token) {
                if (isset($wanted[$token])) {
                    $present[$token] = true;
                }
            }

            if (count($present) > $bestScore) {
                $best = $i;
                $bestScore = count($present);
            }
        }

        $window = implode("\n\n", array_slice($paragraphs, $best));

        if (mb_strlen($window, 'UTF-8') <= $this->snippetChars) {
            return $window;
        }

        $cut = mb_substr($window, 0, $this->snippetChars, 'UTF-8');
        $nextIsSpace = preg_match('/^\s/u', mb_substr($window, $this->snippetChars, 1, 'UTF-8')) === 1;

        if (! $nextIsSpace && preg_match('/^(.*\S)\s+\S*$/su', $cut, $m) === 1) {
            $cut = $m[1];
        }

        return rtrim($cut).'…';
    }
}
