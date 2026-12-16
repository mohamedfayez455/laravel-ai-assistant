<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

use MohamedFayez\AiAssistant\Knowledge\Text\Tokenizer;
use MohamedFayez\AiAssistant\Llm\Message;

/**
 * Local, deterministic ranking of a large tool set (ADR 0014 section 8). Above `tools.ranking.max_tools` only the most
 * relevant tools are offered to the model, chosen with the knowledge tokenizer and BM25 from the USER's messages only
 * (assistant text and tool results never steer the selection). Pure: no state, no clock, no randomness. Ranking never
 * adds a tool and never grants access; the registry and the gateway still gate every call.
 */
final class ToolRanker
{
    public const DEFAULT_MAX_TOOLS = 40;

    public const DEFAULT_CONTEXT_MESSAGES = 3;

    private const K1 = 1.2;

    private const B = 0.75;

    private const MAX_QUERY_TERMS = 64;

    private int $maxTools;

    private int $contextMessages;

    /** @var list<string> */
    private array $always = [];

    /** @var array<string, list<string>> */
    private array $keywords = [];

    /** @var array<string, true> tokenized (kb-tok-1) words that express "delete this" */
    private array $intent = [];

    /**
     * English and Arabic words that express an intent to delete. "cancel" is deliberately absent: it usually means
     * "stop an order or subscription", not "delete a record"; a host whose DELETE route is a cancellation adds it with
     * `tools.ranking.intent_terms`.
     */
    private const INTENT_TERMS = [
        'delete', 'deleted', 'deleting', 'deletes', 'remove', 'removed', 'removing', 'removes', 'erase', 'erased', 'erasing',
        'archive', 'archived', 'archiving', 'trash', 'trashed', 'discard', 'discarded', 'destroy', 'destroyed', 'wipe',
        'حذف', 'احذف', 'احذفي', 'احذفه', 'احذفها', 'امسح', 'امسحي', 'امسحه', 'امسحها', 'مسح', 'ازالة', 'إزالة', 'ازل', 'أزل',
        'ارشف', 'أرشف', 'ارشفة', 'أرشفة', 'شيل', 'شيلي', 'شيله', 'شيلها',
    ];

    /**
     * @param  array<string, mixed>  $config  `ai-assistant.tools.ranking` (missing or invalid keys use the defaults)
     */
    public function __construct(array $config = [])
    {
        $this->maxTools = self::count($config['max_tools'] ?? null, self::DEFAULT_MAX_TOOLS, 0);
        $this->contextMessages = self::count($config['context_messages'] ?? null, self::DEFAULT_CONTEXT_MESSAGES, 1);

        $tokenizer = new Tokenizer;
        $extra = [];
        foreach (is_array($config['intent_terms'] ?? null) ? $config['intent_terms'] : [] as $term) {
            if (is_string($term) && $term !== '') {
                $extra[] = $term;
            }
        }

        foreach ([...self::INTENT_TERMS, ...$extra] as $term) {
            foreach ($tokenizer->tokenize($term) as $token) {
                $this->intent[$token] = true;
            }
        }

        foreach (is_array($config['always'] ?? null) ? $config['always'] : [] as $slug) {
            if (is_string($slug) && $slug !== '') {
                $this->always[] = $slug;
            }
        }

        foreach (is_array($config['keywords'] ?? null) ? $config['keywords'] : [] as $slug => $terms) {
            $list = [];
            foreach (is_array($terms) ? $terms : [$terms] as $term) {
                if (is_string($term) && $term !== '') {
                    $list[] = $term;
                }
            }

            $this->keywords[(string) $slug] = $list;
        }
    }

    /**
     * ADR 0015 §3: a destructive tool is offered only when the USER's own messages match it (BM25 score above zero over the
     * `context_messages` window, with `tools.ranking.keywords`) AND contain a delete-intent word (see INTENT_TERMS); it is
     * scored on its name, slug, keywords and description without the package's own DESTRUCTIVE text. This holds whether ranking is active or not, ignores
     * `ranking.always` and the transcript's used-tool names, and is never zero-score fill. A tool result or a knowledge
     * excerpt travels in a tool-result block, not in user text, so it cannot make one appear; "hi" never does.
     * Every other tool passes through unchanged (and with no destructive tool the input is returned as it is).
     *
     * @param  list<ToolDefinition|BuiltinTool>  $tools
     * @param  list<Message>  $messages  the incoming transcript
     * @return list<ToolDefinition|BuiltinTool>
     */
    public function matching(array $tools, array $messages): array
    {
        $tools = array_values($tools);
        $destructive = false;

        foreach ($tools as $tool) {
            $destructive = $destructive || ($tool instanceof ToolDefinition && $tool->isDestructive());
        }

        if (! $destructive) {
            return $tools;
        }

        $scores = $this->scores($tools, $this->query($messages));
        $kept = [];

        foreach ($tools as $i => $tool) {
            if (! ($tool instanceof ToolDefinition && $tool->isDestructive()) || $scores[$i] > 0.0) {
                $kept[] = $tool;
            }
        }

        return $kept;
    }

    /**
     * @param  list<ToolDefinition|BuiltinTool>  $all  every tool that would be offered, in manifest order, the built-in last
     * @param  list<Message>  $messages  the incoming transcript
     */
    public function rank(array $all, array $messages): RankingResult
    {
        $all = array_values($all);
        $total = count($all);

        if ($this->maxTools === 0 || $total <= $this->maxTools) {
            return new RankingResult($all, $total, $total, false);
        }

        $selected = [];
        $take = function (int $index) use (&$selected): void {
            if (count($selected) < $this->maxTools) {
                $selected[$index] = true;
            }
        };

        $byName = [];
        $bySlug = [];
        foreach ($all as $i => $tool) {
            $byName[$tool->name] = $byName[$tool->name] ?? $i;
            if ($tool instanceof ToolDefinition) {
                $bySlug[$tool->slug] = $bySlug[$tool->slug] ?? $i;
            }
        }

        // Always offered: the built-in tool, tools the transcript already used (most recent first), then the host's list.
        foreach ($all as $i => $tool) {
            if ($tool instanceof BuiltinTool) {
                $take($i);
            }
        }

        // A destructive tool never gets in through a past call or the always list (only through a match, below).
        $plain = static fn (int $i): bool => ! ($all[$i] instanceof ToolDefinition && $all[$i]->isDestructive());

        foreach (array_reverse($this->usedNames($messages)) as $name) {
            if (isset($byName[$name]) && $plain($byName[$name])) {
                $take($byName[$name]);
            }
        }

        foreach ($this->always as $slug) {
            if (isset($bySlug[$slug]) && $plain($bySlug[$slug])) {
                $take($bySlug[$slug]);
            }
        }

        $room = $this->maxTools - count($selected);

        if ($room > 0) {
            $scores = $this->scores($all, $this->query($messages));
            $rest = [];
            foreach ($all as $i => $tool) {
                // A write is offered only when it matches (or is in the always list above); a destructive tool only when it matches.
                if (! isset($selected[$i]) && ($scores[$i] > 0.0 || ! ($tool instanceof ToolDefinition && $tool->isWrite()))) {
                    $rest[] = $i;
                }
            }

            usort($rest, static fn (int $a, int $b): int => $scores[$b] <=> $scores[$a] ?: $a <=> $b);

            foreach (array_slice($rest, 0, $room) as $i) {
                $selected[$i] = true;
            }
        }

        $tools = [];
        foreach ($all as $i => $tool) {
            if (isset($selected[$i])) {
                $tools[] = $tool;
            }
        }

        return new RankingResult($tools, $total, count($tools), true);
    }

    /**
     * Names of the tools the incoming transcript called, in transcript order (duplicates removed, last use wins).
     *
     * @param  list<Message>  $messages
     * @return list<string>
     */
    private function usedNames(array $messages): array
    {
        $names = [];

        foreach ($messages as $message) {
            if ($message->role !== 'assistant') {
                continue;
            }

            foreach ($message->content as $block) {
                if (($block['type'] ?? null) === 'tool_use' && is_string($block['name'] ?? null)) {
                    $names = array_values(array_diff($names, [$block['name']]));
                    $names[] = $block['name'];
                }
            }
        }

        return $names;
    }

    /**
     * The query: text of user messages only (tool results travel in user messages but are not text blocks), the latest
     * counted twice, the earlier ones once. At most 64 unique terms, latest message first.
     *
     * @param  list<Message>  $messages
     * @return array<string, int> term => weight
     */
    private function query(array $messages): array
    {
        $tokenizer = new Tokenizer;
        $query = [];
        $seen = 0;

        for ($i = count($messages) - 1; $i >= 0 && $seen < $this->contextMessages; $i--) {
            if ($messages[$i]->role !== 'user') {
                continue;
            }

            $text = $messages[$i]->text();
            if (trim($text) === '') {
                continue;
            }

            $weight = $seen === 0 ? 2 : 1;
            $seen++;

            foreach ($tokenizer->tokenize($text) as $term) {
                if (isset($query[$term])) {
                    $query[$term] += $weight;
                } elseif (count($query) < self::MAX_QUERY_TERMS) {
                    $query[$term] = $weight;
                }
            }
        }

        return $query;
    }

    /**
     * BM25 of every tool against the query (knowledge defaults, same IDF as Bm25Searcher), rounded, by index.
     *
     * @param  list<ToolDefinition|BuiltinTool>  $all
     * @param  array<string, int>  $query
     * @return array<int, float>
     */
    private function scores(array $all, array $query): array
    {
        $scores = array_fill(0, count($all), 0.0);

        if ($query === []) {
            return $scores;
        }

        $tokenizer = new Tokenizer;
        $docs = [];
        $lengthSum = 0;
        $df = [];

        foreach ($all as $i => $tool) {
            $tf = $this->document($tool, $tokenizer);
            $docs[$i] = [$tf, array_sum($tf)];
            $lengthSum += $docs[$i][1];

            foreach (array_keys(array_intersect_key($tf, $query)) as $term) {
                $df[$term] = ($df[$term] ?? 0) + 1;
            }
        }

        $n = count($all);
        $avgdl = $lengthSum > 0 ? $lengthSum / $n : 1.0;

        $intent = array_intersect_key($this->intent, $query) !== [];

        foreach ($docs as $i => [$tf, $length]) {
            $score = 0.0;

            // A destructive tool needs a delete-intent word in the user's own text, whatever else matches.
            if (! $intent && $all[$i] instanceof ToolDefinition && $all[$i]->isDestructive()) {
                continue;
            }

            foreach ($query as $term => $weight) {
                if (! isset($tf[$term])) {
                    continue;
                }

                $idf = log(1 + ($n - $df[$term] + 0.5) / ($df[$term] + 0.5));
                $score += $weight * $idf * $tf[$term] * (self::K1 + 1) / ($tf[$term] + self::K1 * (1 - self::B + self::B * $length / $avgdl));
            }

            $scores[$i] = round($score, 9);
        }

        return $scores;
    }

    /**
     * Term frequencies of a tool: name (x2), description, parameter names and descriptions, ranking keywords (x2).
     *
     * @return array<string, int>
     */
    private function document(ToolDefinition|BuiltinTool $tool, Tokenizer $tokenizer): array
    {
        $tf = [];
        $add = static function (array $terms, int $times) use (&$tf): void {
            foreach ($terms as $term) {
                $tf[$term] = ($tf[$term] ?? 0) + $times;
            }
        };

        $add($tokenizer->tokenize(self::split($tool->name)), 2);

        if ($tool instanceof ToolDefinition && $tool->isDestructive()) {
            // Name, slug, keywords and the host's own description only: not the package's DESTRUCTIVE text, not parameters.
            $add($tokenizer->tokenize(self::split($tool->slug)), 1);
            $marker = strpos($tool->description, ToolDefinition::DESTRUCTIVE_MARKER);
            $add($tokenizer->tokenize($marker === false ? $tool->description : substr($tool->description, 0, $marker)), 1);

            foreach ($this->keywords[$tool->slug] ?? [] as $keyword) {
                $add($tokenizer->tokenize($keyword), 2);
            }

            return $tf;
        }

        $add($tokenizer->tokenize($tool->description), 1);

        $properties = $tool->inputSchema['properties'] ?? [];
        foreach (is_array($properties) ? $properties : [] as $name => $schema) {
            $add($tokenizer->tokenize(self::split((string) $name)), 1);

            if (is_array($schema) && is_string($schema['description'] ?? null)) {
                $add($tokenizer->tokenize($schema['description']), 1);
            }
        }

        if ($tool instanceof ToolDefinition) {
            foreach ($this->keywords[$tool->slug] ?? [] as $keyword) {
                $add($tokenizer->tokenize($keyword), 2);
            }
        }

        return $tf;
    }

    /**
     * Separators and camelCase boundaries become spaces (the tokenizer lower-cases afterwards).
     */
    private static function split(string $identifier): string
    {
        $spaced = preg_replace('/(?<=[\p{Ll}\p{N}])(?=\p{Lu})|[_.\-]+/u', ' ', $identifier);

        return $spaced ?? $identifier;
    }

    /**
     * @param  mixed  $value
     */
    private static function count($value, int $default, int $min): int
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value >= $min ? (int) $value : $default;
    }
}
