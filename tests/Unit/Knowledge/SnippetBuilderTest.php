<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Knowledge;

use MohamedFayez\AiAssistant\Knowledge\Search\SnippetBuilder;
use MohamedFayez\AiAssistant\Knowledge\Text\Tokenizer;
use PHPUnit\Framework\TestCase;

final class SnippetBuilderTest extends TestCase
{
    private function builder(int $chars = 120): SnippetBuilder
    {
        return new SnippetBuilder(new Tokenizer, $chars);
    }

    public function test_short_text_is_returned_whole(): void
    {
        self::assertSame("Short.\n\nText.", $this->builder()->build("Short.\n\nText.", ['short']));
    }

    public function test_window_starts_at_the_paragraph_with_most_query_words(): void
    {
        $text = "Intro paragraph about nothing in particular that keeps going for a while.\n\n"
            ."Middle paragraph mentions refund once.\n\n"
            .'Final paragraph has refund and shipping together.';

        $snippet = $this->builder(120)->build($text, ['refund', 'shipping']);

        self::assertStringStartsWith('Final paragraph', $snippet);
        self::assertStringNotContainsString('Intro', $snippet);
    }

    public function test_earliest_paragraph_wins_ties(): void
    {
        $text = "First mentions needle here and is long enough to matter.\n\nSecond also mentions needle and is long enough too.\n\nThird filler.";

        self::assertStringStartsWith('First', $this->builder(80)->build($text, ['needle']));
    }

    public function test_extends_over_following_paragraphs_and_cuts_at_whitespace_with_an_ellipsis(): void
    {
        $text = "Alpha needle.\n\n".str_repeat('lorem ipsum dolor ', 20);

        $snippet = $this->builder(60)->build($text, ['needle']);

        self::assertLessThanOrEqual(61, mb_strlen($snippet));
        self::assertStringEndsWith('…', $snippet);
        self::assertStringStartsWith("Alpha needle.\n\nlorem", $snippet);
        self::assertDoesNotMatchRegularExpression('/\s…$/u', $snippet);
        self::assertMatchesRegularExpression('/(lorem|ipsum|dolor)…$/u', $snippet);
    }

    public function test_unbroken_text_is_cut_at_the_cap(): void
    {
        $snippet = $this->builder(50)->build(str_repeat('x', 200), ['x']);

        self::assertSame(str_repeat('x', 50).'…', $snippet);
    }

    public function test_arabic_text_is_measured_in_characters(): void
    {
        $text = str_repeat('استرداد المبلغ ', 20);
        $snippet = $this->builder(40)->build($text, ['استرداد']);

        self::assertLessThanOrEqual(41, mb_strlen($snippet));
        self::assertStringEndsWith('…', $snippet);
    }

    public function test_is_deterministic(): void
    {
        $text = str_repeat("Paragraph with refund words.\n\n", 30);

        self::assertSame($this->builder()->build($text, ['refund']), $this->builder()->build($text, ['refund']));
    }
}
