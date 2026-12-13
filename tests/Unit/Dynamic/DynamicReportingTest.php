<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Dynamic;

use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Reporting\CliSummaryRenderer;
use MohamedFayez\AiAssistant\Reporting\MarkdownReporter;
use MohamedFayez\AiAssistant\Tests\Concerns\BuildsTraces;
use PHPUnit\Framework\TestCase;

final class DynamicReportingTest extends TestCase
{
    use BuildsTraces;

    private function hostile(): DiscoveryResult
    {
        $result = $this->discoverShop([$this->record()]);

        foreach ($result->operations as $op) {
            if ($op->slug === 'order.get') {
                $op->dynamic['tests'] = ["Evil`\n# Heading\x1b[31m::t<script>"];
                $op->dynamic['status'] = '*bold*';
                foreach ($op->evidence as $e) {
                    if ($e->isDynamic()) {
                        $e->statement = "Runtime: **x** [link](http://evil) <b>\n## h";
                    }
                }
            }
        }
        $result->meta['dynamic']['rejected_files'] = [['file' => "x`.jsonl\n", 'reason' => '<img src=x> |']];

        return $result;
    }

    public function test_markdown_tags_runtime_evidence_and_escapes_trace_derived_text(): void
    {
        $markdown = (new MarkdownReporter)->render($this->hostile());

        self::assertStringContainsString('`[runtime]`', $markdown);
        self::assertStringContainsString('Runtime: \*\*x\*\* \[link\](http://evil) \<b\> \#\# h', $markdown);
        self::assertStringNotContainsString("\n## h", $markdown, 'a trace string cannot start a heading');
        self::assertStringContainsString('::t<script>`', $markdown, 'only ever inside a code span');
        self::assertStringNotContainsString("\x1b", $markdown);
        self::assertStringNotContainsString('<img src=x>', $markdown);
        self::assertStringContainsString("`Evil' # Heading", $markdown, 'code spans lose backticks and line breaks');
        self::assertStringContainsString('\*bold\*', $markdown);
    }

    public function test_markdown_is_unchanged_without_traces(): void
    {
        $markdown = (new MarkdownReporter)->render($this->discoverShop(null));

        self::assertStringNotContainsString('[runtime]', $markdown);
        self::assertStringNotContainsString('Runtime traces', $markdown);
        self::assertStringContainsString('> Deterministic static analysis. No code was executed or modified. No LLM was used.', $markdown);
    }

    public function test_cli_line_and_findings(): void
    {
        $renderer = new CliSummaryRenderer;

        self::assertNull($renderer->dynamicLine($this->discoverShop(null)));
        self::assertSame([], $renderer->runtimeFindings($this->discoverShop(null)));

        $trace = $this->recordFor('GET', 'orders/{order}/summary', 'OrderController', 'summary', [
            'bound' => [['owned_by_actor' => false] + $this->record()['bound'][0]], 'gates' => [],
        ]);
        $result = $this->discoverShop([$trace, $this->record(), $this->record(['route' => ['uri' => 'nowhere'] + $this->record()['route']])], true);

        self::assertSame(
            'Dynamic corroboration: 0 files, 3 observations — 2 matched, 0 stale, 1 unmatched; 1 corroborated, 1 contradicted.',
            $renderer->dynamicLine($result),
        );
        $findings = $renderer->runtimeFindings($result);
        self::assertCount(1, $findings);
        self::assertStringStartsWith('[runtime] order.summary: Runtime: a non-owner received a successful response', $findings[0]);
    }

    public function test_cli_findings_drop_control_characters(): void
    {
        $result = $this->hostile();
        foreach ($result->operations as $op) {
            foreach ($op->evidence as $e) {
                if ($e->isDynamic()) {
                    $e->strength = 'conflict';
                    $e->statement = "bad\x1b[31m\nline";
                }
            }
        }

        foreach ((new CliSummaryRenderer)->runtimeFindings($result) as $line) {
            self::assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $line);
        }
    }
}
