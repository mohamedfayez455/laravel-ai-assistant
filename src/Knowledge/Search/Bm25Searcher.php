<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Search;

use MohamedFayez\AiAssistant\Knowledge\Index\Partition;

/**
 * BM25 over the chunks the caller may see (ADR 0012 §3.5). Corpus statistics (N, avgdl, df) are computed
 * over visible chunks ONLY, so a document the user cannot see has no influence on what they get back.
 */
final class Bm25Searcher
{
    public function __construct(
        private float $k1,
        private float $b,
        private float $minRelativeScore,
        private int $maxPerDocument,
    ) {}

    /**
     * @param  list<Partition>  $partitions  in a fixed order (it is the last tie-break)
     * @param  list<string>  $terms  unique, already tokenised
     * @return list<SearchHit>
     */
    public function search(array $partitions, AudienceFilter $filter, array $terms, int $limit): array
    {
        $visible = [];
        $n = 0;
        $lengthSum = 0;

        foreach ($partitions as $p => $partition) {
            foreach ($partition->documents() as $d => $document) {
                if ($filter->allows(array_map('strval', (array) ($document['audience'] ?? [])))) {
                    $visible[$p][$d] = true;
                    $n += (int) $document['chunk_count'];
                    $lengthSum += (int) $document['length_sum'];
                }
            }
        }

        if ($n === 0 || $terms === []) {
            return [];
        }

        $avgdl = $lengthSum > 0 ? $lengthSum / $n : 1.0;
        $df = [];
        $matches = [];

        foreach ($terms as $t => $term) {
            foreach ($partitions as $p => $partition) {
                foreach ($partition->postings($term) as [$chunkIndex, $tf]) {
                    if (! isset($visible[$p][$partition->chunk((int) $chunkIndex)['doc']])) {
                        continue;
                    }

                    $df[$t] = ($df[$t] ?? 0) + 1;
                    $matches[] = [$p, (int) $chunkIndex, $t, (int) $tf];
                }
            }
        }

        $scores = [];

        foreach ($matches as [$p, $chunkIndex, $t, $tf]) {
            $idf = log(1 + ($n - $df[$t] + 0.5) / ($df[$t] + 0.5));
            $len = (int) $partitions[$p]->chunk($chunkIndex)['len'];
            $key = $p.':'.$chunkIndex;

            $scores[$key] = ($scores[$key] ?? 0.0)
                + $idf * $tf * ($this->k1 + 1) / ($tf + $this->k1 * (1 - $this->b + $this->b * $len / $avgdl));
        }

        if ($scores === []) {
            return [];
        }

        $threshold = round($this->minRelativeScore * max($scores), 9);
        $ranked = [];

        foreach ($scores as $key => $score) {
            $score = round($score, 9);

            if ($score <= 0.0 || $score < $threshold) {
                continue;
            }

            [$p, $chunkIndex] = array_map('intval', explode(':', (string) $key));
            $chunk = $partitions[$p]->chunk($chunkIndex);
            $document = $partitions[$p]->documents()[$chunk['doc']];

            $ranked[] = ['p' => $p, 'c' => $chunkIndex, 'score' => $score, 'path' => (string) $document['path'], 'ord' => (int) $chunk['ord']];
        }

        usort($ranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score']
            ?: strcmp($a['path'], $b['path'])
            ?: $a['ord'] <=> $b['ord']
            ?: $a['p'] <=> $b['p']);

        $hits = [];
        $perDocument = [];

        foreach ($ranked as $r) {
            $partition = $partitions[$r['p']];
            $chunk = $partition->chunk($r['c']);
            $document = $partition->documents()[$chunk['doc']];
            $docKey = $r['p'].':'.$chunk['doc'];

            if (($perDocument[$docKey] ?? 0) >= $this->maxPerDocument) {
                continue;
            }

            $perDocument[$docKey] = ($perDocument[$docKey] ?? 0) + 1;
            $hits[] = new SearchHit(
                $partition->name(),
                $document['id'].':'.$chunk['ord'],
                $r['score'],
                (string) $document['path'],
                (string) $document['title'],
                (string) $chunk['heading'],
                (string) $chunk['text'],
            );

            if (count($hits) >= $limit) {
                break;
            }
        }

        return $hits;
    }
}
