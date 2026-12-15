<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Testing;

use MohamedFayez\AiAssistant\Contracts\Knowledge\EmbeddingProvider;

/**
 * Deterministic hashing-trick embeddings (L2-normalised) for tests and for future adapters'
 * contract tests. No network, no model.
 *
 * @experimental
 */
final class FakeEmbeddingProvider implements EmbeddingProvider
{
    public function __construct(private int $dimensions = 64, private string $id = 'fake-hash') {}

    public function id(): string
    {
        return $this->id.'-'.$this->dimensions;
    }

    public function dimensions(): int
    {
        return $this->dimensions;
    }

    public function embed(array $texts): array
    {
        $out = [];

        foreach ($texts as $text) {
            $vector = array_fill(0, $this->dimensions, 0.0);
            $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $text, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            foreach ($words as $word) {
                $hash = hash('sha256', $word);
                $index = hexdec(substr($hash, 0, 8)) % $this->dimensions;
                $vector[$index] += hexdec(substr($hash, 8, 1)) % 2 === 0 ? 1.0 : -1.0;
            }

            $norm = sqrt(array_sum(array_map(static fn (float $v): float => $v * $v, $vector)));
            if ($norm > 0.0) {
                $vector = array_map(static fn (float $v): float => $v / $norm, $vector);
            }

            $out[] = array_values($vector);
        }

        return $out;
    }
}
