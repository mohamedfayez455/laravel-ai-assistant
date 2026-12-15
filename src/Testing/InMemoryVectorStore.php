<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Testing;

use MohamedFayez\AiAssistant\Contracts\Vector\VectorStore;

/**
 * Cosine-similarity VectorStore kept in memory, one bucket per partition. For tests and for future
 * adapters' contract tests.
 *
 * @experimental
 */
final class InMemoryVectorStore implements VectorStore
{
    /** @var array<string, array<string, array{vector: list<float>, meta: array<string, mixed>}>> */
    private array $data = [];

    public function upsert(string $partition, array $items): void
    {
        foreach ($items as $item) {
            $this->data[$partition][(string) $item['id']] = [
                'vector' => array_map('floatval', array_values($item['vector'])),
                'meta' => $item['meta'] ?? [],
            ];
        }
    }

    public function search(string $partition, array $vector, int $k, array $filter = []): array
    {
        $hits = [];

        foreach ($this->data[$partition] ?? [] as $id => $item) {
            $id = (string) $id;

            if (! $this->matches($item['meta'], $filter)) {
                continue;
            }

            $hits[] = ['id' => $id, 'score' => $this->cosine($vector, $item['vector']), 'meta' => $item['meta']];
        }

        usort($hits, static function (array $a, array $b): int {
            $byScore = round($b['score'], 9) <=> round($a['score'], 9);

            return $byScore !== 0 ? $byScore : strcmp($a['id'], $b['id']);
        });

        return array_slice($hits, 0, max(0, $k));
    }

    public function delete(string $partition, array $ids): void
    {
        foreach ($ids as $id) {
            unset($this->data[$partition][(string) $id]);
        }
    }

    public function flush(string $partition): void
    {
        unset($this->data[$partition]);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $filter
     */
    private function matches(array $meta, array $filter): bool
    {
        foreach ($filter as $key => $wanted) {
            if (! array_key_exists($key, $meta)) {
                return false;
            }

            $have = is_array($meta[$key]) ? $meta[$key] : [$meta[$key]];
            $accepted = is_array($wanted) ? $wanted : [$wanted];

            $hit = false;
            foreach ($have as $value) {
                if (in_array($value, $accepted, true)) {
                    $hit = true;
                    break;
                }
            }

            if (! $hit) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private function cosine(array $a, array $b): float
    {
        $dot = $na = $nb = 0.0;

        foreach ($a as $i => $value) {
            $other = $b[$i] ?? 0.0;
            $dot += $value * $other;
            $na += $value * $value;
        }

        foreach ($b as $value) {
            $nb += $value * $value;
        }

        return $na > 0.0 && $nb > 0.0 ? $dot / (sqrt($na) * sqrt($nb)) : 0.0;
    }
}
