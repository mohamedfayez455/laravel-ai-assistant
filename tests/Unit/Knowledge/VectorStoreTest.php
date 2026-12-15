<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Knowledge;

use MohamedFayez\AiAssistant\Testing\FakeEmbeddingProvider;
use MohamedFayez\AiAssistant\Testing\InMemoryVectorStore;
use PHPUnit\Framework\TestCase;

final class VectorStoreTest extends TestCase
{
    private function store(): InMemoryVectorStore
    {
        $store = new InMemoryVectorStore;
        $store->upsert('acme', [
            ['id' => 'b', 'vector' => [1.0, 0.0], 'meta' => ['kind' => 'faq', 'tags' => ['x', 'y']]],
            ['id' => 'a', 'vector' => [1.0, 0.0], 'meta' => ['kind' => 'policy', 'tags' => ['y']]],
            ['id' => 'c', 'vector' => [0.0, 1.0], 'meta' => ['kind' => 'faq']],
            ['id' => 'd', 'vector' => [1.0, 1.0], 'meta' => ['kind' => 'faq']],
        ]);
        $store->upsert('globex', [['id' => 'g', 'vector' => [1.0, 0.0], 'meta' => []]]);

        return $store;
    }

    public function test_partitions_are_isolated(): void
    {
        $store = $this->store();

        self::assertSame(['a', 'b', 'd', 'c'], array_column($store->search('acme', [1.0, 0.0], 10), 'id'));
        self::assertSame(['g'], array_column($store->search('globex', [1.0, 0.0], 10), 'id'));
        self::assertSame([], $store->search('initech', [1.0, 0.0], 10));
    }

    public function test_cosine_order_and_ties_by_id(): void
    {
        $hits = $this->store()->search('acme', [1.0, 0.0], 10);

        self::assertSame(['a', 'b'], array_column(array_slice($hits, 0, 2), 'id'));
        self::assertEqualsWithDelta(1.0, $hits[0]['score'], 1e-9);
        self::assertEqualsWithDelta(0.70710678, $hits[2]['score'], 1e-6);
        self::assertEqualsWithDelta(0.0, $hits[3]['score'], 1e-9);
        self::assertSame(['kind' => 'policy', 'tags' => ['y']], $hits[0]['meta']);
    }

    public function test_k_limits_results(): void
    {
        self::assertCount(2, $this->store()->search('acme', [1.0, 0.0], 2));
        self::assertSame([], $this->store()->search('acme', [1.0, 0.0], 0));
    }

    public function test_filters_are_an_and_of_exact_matches_and_lists_mean_in(): void
    {
        $store = $this->store();

        self::assertSame(['b', 'd', 'c'], array_column($store->search('acme', [1.0, 0.0], 10, ['kind' => 'faq']), 'id'));
        self::assertSame(['b'], array_column($store->search('acme', [1.0, 0.0], 10, ['kind' => 'faq', 'tags' => 'x']), 'id'));
        self::assertSame(['a', 'b', 'd', 'c'], array_column($store->search('acme', [1.0, 0.0], 10, ['kind' => ['faq', 'policy']]), 'id'));
        self::assertSame(['a', 'b'], array_column($store->search('acme', [1.0, 0.0], 10, ['tags' => 'y']), 'id'));
        self::assertSame([], $store->search('acme', [1.0, 0.0], 10, ['missing' => 'x']));
    }

    public function test_upsert_replaces_and_delete_and_flush_remove(): void
    {
        $store = $this->store();
        $store->upsert('acme', [['id' => 'a', 'vector' => [0.0, 1.0], 'meta' => ['kind' => 'policy']]]);

        self::assertSame(1.0, round($store->search('acme', [0.0, 1.0], 1)[0]['score'], 6));
        self::assertCount(4, $store->search('acme', [1.0, 0.0], 10));

        $store->delete('acme', ['a', 'zzz']);
        self::assertSame(['b', 'd', 'c'], array_column($store->search('acme', [1.0, 0.0], 10), 'id'));

        $store->flush('acme');
        self::assertSame([], $store->search('acme', [1.0, 0.0], 10));
        self::assertCount(1, $store->search('globex', [1.0, 0.0], 10));
    }

    public function test_zero_vectors_score_zero(): void
    {
        $store = new InMemoryVectorStore;
        $store->upsert('p', [['id' => 'z', 'vector' => [0.0, 0.0], 'meta' => []]]);

        self::assertSame(0.0, $store->search('p', [1.0, 0.0], 1)[0]['score']);
    }

    public function test_fake_embeddings_are_deterministic_normalised_and_similar_for_similar_text(): void
    {
        $provider = new FakeEmbeddingProvider(32);

        $a = $provider->embed(['refund policy for orders', 'refund policy for orders', 'completely different words'])[0];
        $again = (new FakeEmbeddingProvider(32))->embed(['refund policy for orders'])[0];
        [$one, $two, $other] = $provider->embed(['refund policy for orders', 'refund policy', 'volcano astronomy']);

        self::assertSame($a, $again);
        self::assertCount(32, $a);
        self::assertSame(32, $provider->dimensions());
        self::assertSame('fake-hash-32', $provider->id());
        self::assertEqualsWithDelta(1.0, array_sum(array_map(static fn (float $v): float => $v * $v, $one)), 1e-9);

        $store = new InMemoryVectorStore;
        $store->upsert('p', [['id' => 'near', 'vector' => $two, 'meta' => []], ['id' => 'far', 'vector' => $other, 'meta' => []]]);
        self::assertSame('near', $store->search('p', $one, 1)[0]['id']);
        self::assertSame([array_fill(0, 32, 0.0)], $provider->embed(['']));
    }
}
