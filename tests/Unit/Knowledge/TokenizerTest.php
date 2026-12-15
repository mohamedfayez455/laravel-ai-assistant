<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Knowledge;

use MohamedFayez\AiAssistant\Knowledge\Text\LightStemmer;
use MohamedFayez\AiAssistant\Knowledge\Text\TextNormalizer;
use MohamedFayez\AiAssistant\Knowledge\Text\Tokenizer;
use PHPUnit\Framework\TestCase;

final class TokenizerTest extends TestCase
{
    public function test_signature_is_fixed(): void
    {
        self::assertSame('kb-tok-1', Tokenizer::SIGNATURE);
    }

    public function test_arabic_variants_collapse_to_one_form(): void
    {
        $groups = [
            ['أحمد', 'احمد', 'إحمد'],
            ['كِتَاب', 'كتاب'],
            ['تطـــبيق', 'تطبيق'],
            ['مدرسة', 'مدرسه'],
            ['على', 'علي'],
            ['مستشفى', 'مستشفي'],
            ['سؤال', 'سوال'],
            ['شاطئ', 'شاطي'],
            ['فارسی', 'فارسي'],
            ['کتاب', 'كتاب'],
        ];

        foreach ($groups as $group) {
            $normal = array_map([TextNormalizer::class, 'normalize'], $group);
            self::assertCount(1, array_unique($normal), implode(' / ', $group));
        }
    }

    public function test_arabic_indic_digits_become_ascii(): void
    {
        self::assertSame('123', TextNormalizer::normalize('١٢٣'));
        self::assertSame('2024', TextNormalizer::normalize('۲۰۲۴'));
        self::assertSame(['14', 'يوما'], (new Tokenizer)->tokenize('١٤ يوما'));
    }

    public function test_definite_article_prefixes_are_stripped_when_two_letters_remain(): void
    {
        $tokenizer = new Tokenizer;

        foreach (['والطلب', 'بالطلب', 'للطلب', 'الطلب', 'طلب'] as $word) {
            self::assertSame(['طلب'], $tokenizer->tokenize($word), $word);
        }

        // Nothing is left to strip: the token is kept (and "ال" is too short to be a word anyway).
        self::assertSame('والد', LightStemmer::stem('والد'));
        self::assertSame('ال', LightStemmer::stem('ال'));
        self::assertSame('بالغ', LightStemmer::stem('بالغ'));
    }

    public function test_stop_words_in_both_languages(): void
    {
        $tokenizer = new Tokenizer;

        self::assertSame([], $tokenizer->tokenize('How do I to the of the about'));
        self::assertSame(['refund'], $tokenizer->tokenize('What is the refund'));
        self::assertSame([], $tokenizer->tokenize('كيف هل في من على'));
        self::assertSame(['استرداد'], $tokenizer->tokenize('كيف الاسترداد'));
    }

    public function test_host_stop_words_are_normalised_on_load(): void
    {
        $tokenizer = new Tokenizer(['Café', 'ACME']);

        self::assertSame(['invoice'], $tokenizer->tokenize('cafe acme café invoice'));
    }

    public function test_latin_folding(): void
    {
        $tokenizer = new Tokenizer;

        self::assertSame(['cafe'], $tokenizer->tokenize('Café'));
        self::assertSame(['strasse'], $tokenizer->tokenize('Straße'));
        self::assertSame(['aether'], $tokenizer->tokenize('Æther'));
        self::assertSame(['lodz'], $tokenizer->tokenize('Łódź'));
        self::assertSame(['naive'], $tokenizer->tokenize('naïve'));
        // A combining mark that is not in the table is removed too.
        self::assertSame(['cafe'], $tokenizer->tokenize("cafe\u{0301}"));
    }

    public function test_s_stemmer_table(): void
    {
        $expected = [
            'policies' => 'policy', 'orders' => 'order', 'class' => 'class', 'status' => 'status',
            'goes' => 'goe', 'boxes' => 'boxe', 'ties' => 'ty', 'cats' => 'cat', 'bus' => 'bus',
            'queries' => 'query', 'plans' => 'plan', 'tree' => 'tree',
        ];

        foreach ($expected as $word => $stem) {
            self::assertSame($stem, LightStemmer::stem($word), $word);
        }
    }

    public function test_length_limits(): void
    {
        $tokenizer = new Tokenizer;

        self::assertSame(['ab'], $tokenizer->tokenize('a ab'));
        self::assertSame([], $tokenizer->tokenize(str_repeat('x', 65)));
        self::assertSame([str_repeat('x', 64)], $tokenizer->tokenize(str_repeat('x', 64)));
        self::assertSame(['42'], $tokenizer->tokenize('7 42'));
    }

    public function test_mixed_script_and_punctuation(): void
    {
        $tokens = (new Tokenizer)->tokenize('Refund policy: سياسة الاسترداد (v2.0)!');

        self::assertSame(['refund', 'policy', 'سياسه', 'استرداد', 'v2'], $tokens);
    }

    public function test_documents_and_queries_go_through_the_same_pipeline(): void
    {
        $tokenizer = new Tokenizer;

        self::assertSame($tokenizer->tokenize('The Policies, ORDERS!'), $tokenizer->tokenize('policies orders'));
        self::assertSame(['policy', 'order'], $tokenizer->tokenize('policies orders'));
    }

    public function test_numeric_tokens_are_kept_as_strings(): void
    {
        $tokens = (new Tokenizer)->tokenize('2024 10');

        self::assertSame(['2024', '10'], $tokens);
        self::assertIsString($tokens[0]);
    }
}
