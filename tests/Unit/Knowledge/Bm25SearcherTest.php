<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Knowledge;

use MohamedFayez\AiAssistant\Knowledge\Ingest\Document;
use MohamedFayez\AiAssistant\Knowledge\Search\AudienceFilter;
use MohamedFayez\AiAssistant\Knowledge\Search\Bm25Searcher;
use MohamedFayez\AiAssistant\Knowledge\Search\SearchHit;
use MohamedFayez\AiAssistant\Tests\Concerns\BuildsKnowledgePartitions;
use PHPUnit\Framework\TestCase;

final class Bm25SearcherTest extends TestCase
{
    use BuildsKnowledgePartitions;

    private function searcher(float $min = 0.25, int $perDoc = 2): Bm25Searcher
    {
        return new Bm25Searcher(1.2, 0.75, $min, $perDoc);
    }

    /**
     * @return list<Document>
     */
    private function corpus(): array
    {
        return [
            $this->doc('a.md', ['apple apple banana']),
            $this->doc('b.md', ['banana cherry']),
            $this->doc('c.md', ['cherry cherry cherry date']),
        ];
    }

    /**
     * @param  list<SearchHit>  $hits
     * @return list<string>
     */
    private function sources(array $hits): array
    {
        return array_map(static fn (SearchHit $h): string => $h->source, $hits);
    }

    public function test_hand_computed_scores(): void
    {
        $partition = $this->partition($this->corpus());

        $hits = $this->searcher()->search([$partition], AudienceFilter::unrestricted(), ['banana'], 10);

        self::assertSame(['b.md', 'a.md'], $this->sources($hits));
        self::assertEqualsWithDelta(0.544214729, $hits[0]->score, 1e-9);
        self::assertEqualsWithDelta(0.470003629, $hits[1]->score, 1e-9);

        $hits = $this->searcher()->search([$partition], AudienceFilter::unrestricted(), ['apple', 'banana'], 10);
        self::assertSame(['a.md', 'b.md'], $this->sources($hits));
        self::assertEqualsWithDelta(1.818643852, $hits[0]->score, 1e-9);

        $hits = $this->searcher()->search([$partition], AudienceFilter::unrestricted(), ['cherry'], 10);
        self::assertSame(['c.md', 'b.md'], $this->sources($hits));
        self::assertEqualsWithDelta(0.689338656, $hits[0]->score, 1e-9);
    }

    public function test_hit_fields_never_include_anything_but_the_expected_data(): void
    {
        $hit = $this->searcher()->search([$this->partition($this->corpus())], AudienceFilter::unrestricted(), ['date'], 5)[0];

        self::assertSame('c.md', $hit->source);
        self::assertSame('C', $hit->title);
        self::assertSame('x', $hit->heading);
        self::assertSame('cherry cherry cherry date', $hit->text);
        self::assertSame('shared', $hit->partition);
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}:0$/', $hit->chunkId);
    }

    public function test_min_relative_score_drops_weak_matches(): void
    {
        $partition = $this->partition($this->corpus());

        $hits = $this->searcher(0.6)->search([$partition], AudienceFilter::unrestricted(), ['apple', 'banana'], 10);

        self::assertSame(['a.md'], $this->sources($hits));
    }

    public function test_ties_are_broken_by_path_then_chunk_ordinal(): void
    {
        $partition = $this->partition([
            $this->doc('z.md', ['same words here']),
            $this->doc('m.md', ['same words here', 'same words here']),
            $this->doc('a.md', ['same words here']),
        ]);

        $hits = $this->searcher(0.25, 5)->search([$partition], AudienceFilter::unrestricted(), ['same'], 10);

        self::assertSame(['a.md', 'm.md', 'm.md', 'z.md'], $this->sources($hits));
        self::assertSame([0, 0, 1, 0], array_map(static fn (SearchHit $h): int => (int) substr($h->chunkId, -1), $hits));
    }

    public function test_max_per_document_and_limit(): void
    {
        $partition = $this->partition([
            $this->doc('big.md', ['needle one', 'needle two', 'needle three']),
            $this->doc('other.md', ['needle other']),
        ]);

        $hits = $this->searcher(0.0, 2)->search([$partition], AudienceFilter::unrestricted(), ['needle'], 10);
        self::assertCount(3, $hits);
        self::assertSame(2, count(array_filter($this->sources($hits), static fn (string $s): bool => $s === 'big.md')));

        self::assertCount(1, $this->searcher(0.0, 2)->search([$partition], AudienceFilter::unrestricted(), ['needle'], 1));
        self::assertCount(3, $this->searcher(0.0, 5)->search([$partition], AudienceFilter::unrestricted(), ['needle'], 3));
    }

    public function test_no_matches_and_no_terms(): void
    {
        $partition = $this->partition($this->corpus());

        self::assertSame([], $this->searcher()->search([$partition], AudienceFilter::unrestricted(), ['zebra'], 5));
        self::assertSame([], $this->searcher()->search([$partition], AudienceFilter::unrestricted(), [], 5));
        self::assertSame([], $this->searcher()->search([], AudienceFilter::unrestricted(), ['banana'], 5));
    }

    public function test_a_restricted_document_changes_no_score_for_a_user_who_cannot_see_it(): void
    {
        $visible = $this->corpus();
        $restricted = $this->doc('hidden.md', ['banana banana banana banana cherry zebra'], ['ability:secret']);

        $without = $this->partition($visible);
        $with = $this->partition(array_merge($visible, [$restricted]));
        $anonymous = AudienceFilter::anonymous();

        foreach ([['banana'], ['cherry'], ['apple', 'banana'], ['zebra']] as $terms) {
            $a = $this->searcher()->search([$without], $anonymous, $terms, 10);
            $b = $this->searcher()->search([$with], $anonymous, $terms, 10);

            self::assertEquals($a, $b, implode(',', $terms));
        }

        // Sanity: for someone who CAN see it, the document does exist and does change the ranking.
        $seen = $this->searcher()->search([$with], AudienceFilter::unrestricted(), ['zebra'], 10);
        self::assertSame(['hidden.md'], $this->sources($seen));
    }

    public function test_a_restricted_only_word_leaks_nothing(): void
    {
        $partition = $this->partition([
            $this->doc('open.md', ['ordinary text']),
            $this->doc('closed.md', ['classified ordinary'], ['ability:secret']),
        ]);

        self::assertSame([], $this->searcher()->search([$partition], AudienceFilter::anonymous(), ['classified'], 10));
        self::assertSame(['open.md'], $this->sources($this->searcher()->search([$partition], AudienceFilter::anonymous(), ['ordinary'], 10)));
    }

    public function test_hits_from_two_partitions_are_ranked_together(): void
    {
        $shared = $this->partition([$this->doc('faq.md', ['pricing question answered'])]);
        $acme = $this->partition([$this->doc('pricing.md', ['pricing pricing details'])], 'acme');

        $hits = $this->searcher()->search([$shared, $acme], AudienceFilter::unrestricted(), ['pricing'], 10);

        self::assertSame(['pricing.md', 'faq.md'], $this->sources($hits));
        self::assertSame($acme->name(), $hits[0]->partition);
        self::assertSame('shared', $hits[1]->partition);
    }
}
