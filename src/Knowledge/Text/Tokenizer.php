<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Text;

/**
 * The English + Arabic tokenizer (ADR 0012 §2.3). One pipeline for documents and queries; changing
 * its behaviour requires a new SIGNATURE, which marks every existing index stale.
 */
final class Tokenizer
{
    public const SIGNATURE = 'kb-tok-1';

    private StopWords $stopWords;

    /**
     * @param  list<string>  $extraStopWords
     */
    public function __construct(array $extraStopWords = [])
    {
        $this->stopWords = new StopWords($extraStopWords);
    }

    /**
     * Tokens in text order, duplicates kept (term frequency counts them).
     *
     * @return list<string>
     */
    public function tokenize(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', TextNormalizer::normalize($text), -1, PREG_SPLIT_NO_EMPTY);
        $out = [];

        foreach ($parts ?: [] as $token) {
            $length = mb_strlen($token, 'UTF-8');

            if ($length < 2 || $length > 64 || $this->stopWords->contains($token)) {
                continue;
            }

            $out[] = LightStemmer::stem($token);
        }

        return $out;
    }
}
