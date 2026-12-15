<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Contracts\Vector;

/**
 * A vector index. The partition is a MANDATORY first argument of every method, so tenant scoping
 * cannot be forgotten in a filter (isolation by construction).
 *
 * @experimental Contract only in 1.4: nothing in the runtime resolves it, and it is not part of the
 *               stable 1.x contract.
 */
interface VectorStore
{
    /**
     * Insert or replace items by id.
     *
     * @param  list<array{id: string, vector: list<float>, meta: array<string, scalar|list<scalar>>}>  $items
     */
    public function upsert(string $partition, array $items): void;

    /**
     * @param  list<float>  $vector
     * @param  array<string, scalar|list<scalar>>  $filter  AND of exact matches; a list = IN
     * @return list<array{id: string, score: float, meta: array<string, mixed>}> best first, ties by id
     */
    public function search(string $partition, array $vector, int $k, array $filter = []): array;

    /**
     * @param  list<string>  $ids
     */
    public function delete(string $partition, array $ids): void;

    /**
     * Remove every vector of the partition.
     */
    public function flush(string $partition): void;
}
