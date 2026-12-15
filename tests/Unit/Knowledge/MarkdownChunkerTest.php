<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Knowledge;

use MohamedFayez\AiAssistant\Knowledge\Ingest\MarkdownChunker;
use PHPUnit\Framework\TestCase;

final class MarkdownChunkerTest extends TestCase
{
    public function test_heading_paths_and_leading_title_is_not_repeated(): void
    {
        $body = "# Pricing\n\nIntro text.\n\n## Plans\n\nPlan text.\n\n### Annual\n\nAnnual text.\n\n## Support\n\nSupport text.\n";

        $chunks = (new MarkdownChunker)->chunk('Pricing', $body);

        self::assertSame(
            ['Pricing', 'Pricing › Plans', 'Pricing › Plans › Annual', 'Pricing › Support'],
            array_map(static fn ($c): string => $c->heading, $chunks),
        );
        self::assertSame(['Intro text.', 'Plan text.', 'Annual text.', 'Support text.'], array_map(static fn ($c): string => $c->text, $chunks));
    }

    public function test_a_different_leading_heading_is_kept(): void
    {
        $chunks = (new MarkdownChunker)->chunk('Custom title', "# Other\n\nText.\n");

        self::assertSame('Custom title › Other', $chunks[0]->heading);
    }

    public function test_hash_lines_inside_fenced_code_are_not_headings(): void
    {
        $body = "# T\n\nBefore.\n\n```bash\n# not a heading\n## nor this\n```\n\n~~~\n# still code\n~~~\n\n## Real\n\nAfter.\n";

        $chunks = (new MarkdownChunker)->chunk('T', $body);

        self::assertSame(['T', 'T › Real'], array_map(static fn ($c): string => $c->heading, $chunks));
        self::assertStringContainsString('# not a heading', $chunks[0]->text);
        self::assertStringContainsString('# still code', $chunks[0]->text);
    }

    public function test_first_title_ignores_code_and_deeper_headings(): void
    {
        $chunker = new MarkdownChunker;

        self::assertSame('Real', $chunker->firstTitle("```\n# fake\n```\n## sub\n# Real\n"));
        self::assertNull($chunker->firstTitle("## only sub\ntext"));
    }

    public function test_sections_without_body_are_dropped(): void
    {
        $chunks = (new MarkdownChunker)->chunk('T', "# T\n\n## Empty\n\n## Full\n\ntext\n");

        self::assertCount(1, $chunks);
        self::assertSame('T › Full', $chunks[0]->heading);
        self::assertSame([], (new MarkdownChunker)->chunk('T', "   \n\n"));
    }

    public function test_plain_text_is_one_section_titled_by_the_title(): void
    {
        $chunks = (new MarkdownChunker)->chunk('Hours', "# looks like a heading\n\ntext", true);

        self::assertCount(1, $chunks);
        self::assertSame('Hours', $chunks[0]->heading);
        self::assertStringContainsString('# looks like a heading', $chunks[0]->text);
    }

    public function test_long_sections_split_on_paragraphs(): void
    {
        $paragraphs = [str_repeat('alpha ', 30), str_repeat('beta ', 30), str_repeat('gamma ', 30)];
        $chunks = (new MarkdownChunker(400))->chunk('T', implode("\n\n", array_map('trim', $paragraphs)));

        self::assertCount(2, $chunks);
        self::assertStringContainsString('alpha', $chunks[0]->text);
        self::assertStringContainsString('beta', $chunks[0]->text);
        self::assertStringContainsString('gamma', $chunks[1]->text);

        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(400, mb_strlen($chunk->text));
        }
    }

    public function test_long_paragraphs_split_on_sentences_including_arabic_question_marks(): void
    {
        $sentences = [];
        for ($i = 0; $i < 12; $i++) {
            $sentences[] = 'هل يمكن استرداد المبلغ رقم '.$i.'؟';
        }

        $chunks = (new MarkdownChunker(100))->chunk('T', implode(' ', $sentences));

        self::assertGreaterThan(1, count($chunks));

        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(100, mb_strlen($chunk->text));
            self::assertStringEndsWith('؟', $chunk->text);
        }

        self::assertSame(implode(' ', $sentences), implode(' ', array_map(static fn ($c): string => $c->text, $chunks)));
    }

    public function test_text_without_any_boundary_is_hard_split(): void
    {
        $chunks = (new MarkdownChunker(100))->chunk('T', str_repeat('x', 250));

        self::assertSame([100, 100, 50], array_map(static fn ($c): int => mb_strlen($c->text), $chunks));
    }

    public function test_hard_split_prefers_a_whitespace_boundary(): void
    {
        $text = str_repeat('word ', 60);
        $chunks = (new MarkdownChunker(100))->chunk('T', trim($text));

        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(100, mb_strlen($chunk->text));
            self::assertMatchesRegularExpression('/^(word )*word$/', $chunk->text);
        }
    }

    public function test_no_chunk_is_ever_empty(): void
    {
        $body = "# T\n\n\n\n## A\n\n   \n\n## B\n\nx\n\n\n\n\n## C\n";

        foreach ((new MarkdownChunker(50))->chunk('T', $body) as $chunk) {
            self::assertNotSame('', trim($chunk->text));
        }
    }
}
