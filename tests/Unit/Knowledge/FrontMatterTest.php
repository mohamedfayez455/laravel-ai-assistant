<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Knowledge;

use MohamedFayez\AiAssistant\Knowledge\Exceptions\DocumentSkipped;
use MohamedFayez\AiAssistant\Knowledge\Ingest\FrontMatter;
use PHPUnit\Framework\TestCase;

final class FrontMatterTest extends TestCase
{
    public function test_no_front_matter_leaves_the_text_alone(): void
    {
        $parsed = (new FrontMatter)->parse("# Title\n\ntext");

        self::assertSame([], $parsed['meta']);
        self::assertSame("# Title\n\ntext", $parsed['body']);
    }

    public function test_every_supported_form(): void
    {
        $text = <<<'MD'
---
# a comment
title: Refund policy
quoted: "A \"quoted\" title"
single: 'it''s fine'
audience: [users, "ability:view docs"]
tags:
  - billing
  - "two words"
tenant: 42
status: published # trailing comment
empty:
...
Body starts here
MD;

        $parsed = (new FrontMatter)->parse($text);

        self::assertSame('Refund policy', $parsed['meta']['title']);
        self::assertSame('A "quoted" title', $parsed['meta']['quoted']);
        self::assertSame("it's fine", $parsed['meta']['single']);
        self::assertSame(['users', 'ability:view docs'], $parsed['meta']['audience']);
        self::assertSame(['billing', 'two words'], $parsed['meta']['tags']);
        self::assertSame('42', $parsed['meta']['tenant']);
        self::assertSame('published', $parsed['meta']['status']);
        self::assertSame('', $parsed['meta']['empty']);
        self::assertSame('Body starts here', $parsed['body']);
    }

    public function test_commas_inside_quotes_stay_in_the_item(): void
    {
        $parsed = (new FrontMatter)->parse("---\ntags: [\"a, b\", c]\n---\nx");

        self::assertSame(['a, b', 'c'], $parsed['meta']['tags']);
    }

    /**
     * @return array<string, string>
     */
    private function rejected(): array
    {
        return [
            'unclosed' => "---\ntitle: x\n\n# Heading\n",
            'anchor' => "---\ntitle: &a x\n---\nbody",
            'alias' => "---\ntitle: *a\n---\nbody",
            'tag' => "---\ntitle: !!str x\n---\nbody",
            'block scalar' => "---\ntitle: |\n  text\n---\nbody",
            'folded scalar' => "---\ntitle: >\n  text\n---\nbody",
            'nested map' => "---\nouter:\n  inner: value\n---\nbody",
            'inline map' => "---\nouter: {a: 1}\n---\nbody",
            'nested map as scalar' => "---\nouter: a: b\n---\nbody",
            'nested list' => "---\ntags: [a, [b]]\n---\nbody",
            'unterminated list' => "---\ntags: [a, b\n---\nbody",
            'unterminated quote' => "---\ntitle: \"abc\n---\nbody",
            'list item without key' => "---\n- a\n---\nbody",
            'duplicate key' => "---\ntitle: a\ntitle: b\n---\nbody",
            'garbage line' => "---\nnot a key value\n---\nbody",
            'indented continuation' => "---\ntitle: a\n  continued\n---\nbody",
        ];
    }

    public function test_rejected_forms(): void
    {
        foreach ($this->rejected() as $case => $text) {
            try {
                (new FrontMatter)->parse($text);
                self::fail('Expected "'.$case.'" to be rejected.');
            } catch (DocumentSkipped $e) {
                self::assertSame('invalid_front_matter', $e->reason, $case);
            }
        }
    }

    public function test_caps(): void
    {
        $tooManyLines = "---\n".str_repeat("k: v\n", 65)."---\nbody";
        $lines = [];
        for ($i = 0; $i < 64; $i++) {
            $lines[] = 'key'.$i.': v';
        }
        $atLimit = "---\n".implode("\n", $lines)."\n---\nbody";
        $tooBig = "---\ntitle: ".str_repeat('x', 9000)."\n---\nbody";

        self::assertCount(64, (new FrontMatter)->parse($atLimit)['meta']);

        foreach ([$tooManyLines, $tooBig] as $text) {
            try {
                (new FrontMatter)->parse($text);
                self::fail('Expected a cap to be enforced.');
            } catch (DocumentSkipped $e) {
                self::assertSame('invalid_front_matter', $e->reason);
            }
        }
    }

    public function test_a_bom_and_blank_lines_before_the_opening_delimiter_are_tolerated(): void
    {
        foreach (["\xEF\xBB\xBF---\naudience: public\n---\nbody", "\n\n  \t\n---\naudience: public\n---\nbody", "\xEF\xBB\xBF\n\n---\naudience: public\n---\nbody"] as $text) {
            $parsed = (new FrontMatter)->parse($text);

            self::assertSame(['audience' => 'public'], $parsed['meta']);
            self::assertSame('body', $parsed['body']);
        }
    }

    public function test_case_variants_of_known_keys_are_refused(): void
    {
        foreach (['Audience: public', 'TENANT: acme', 'Status: draft', 'Tags: [a]', 'tItle: x'] as $line) {
            try {
                (new FrontMatter)->parse("---\n{$line}\n---\nbody");
                self::fail($line);
            } catch (DocumentSkipped $e) {
                self::assertSame('invalid_front_matter', $e->reason, $line);
            }
        }

        // Other keys keep their spelling freedom.
        self::assertSame(['Author' => 'me'], (new FrontMatter)->parse("---\nAuthor: me\n---\nbody")['meta']);
    }

    public function test_a_metadata_block_that_is_not_recognised_is_refused(): void
    {
        foreach (["<!-- note -->\n---\naudience: guard:admin\n---\nbody", "<!--\nmulti\n-->\naudience: guard:admin\n---\nbody", "audience: guard:admin\ntenant: acme\n---\nbody"] as $text) {
            try {
                (new FrontMatter)->parse($text);
                self::fail($text);
            } catch (DocumentSkipped $e) {
                self::assertSame('invalid_front_matter', $e->reason);
            }
        }

        // Ordinary prose and thematic breaks are not metadata.
        foreach (["Intro\n\n---\n\ntext", "# Title\n---\ntext", "Author: me\n---\ntext", "Note: this is prose.\nMore prose here.\n---\ntext"] as $text) {
            self::assertSame([], (new FrontMatter)->parse($text)['meta']);
        }
    }
}
