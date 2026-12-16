<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Destructive;

use MohamedFayez\AiAssistant\Llm\Message;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolRanker;
use PHPUnit\Framework\TestCase;

/**
 * ADR 0015 §3: ToolRanker::matching() keeps a destructive tool only when the user's own messages match it, never fills,
 * and leaves every other tool and an input without a destructive tool exactly as it is.
 */
final class ToolRankerMatchingTest extends TestCase
{
    private function read(string $name, string $description): ToolDefinition
    {
        return new ToolDefinition($name, $name, $description, ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false], [
            'method' => 'GET', 'uri' => $name, 'route_name' => null, 'action' => 'A@b', 'path_params' => [], 'query_params' => [], 'auth_guards' => [],
        ]);
    }

    private function destructive(string $name = 'address_delete', string $description = 'Delete one of your saved addresses. DESTRUCTIVE.', string $param = 'address'): ToolDefinition
    {
        return new ToolDefinition($name, str_replace('_', '.', $name), $description, [
            'type' => 'object', 'properties' => [$param => ['type' => 'integer', 'description' => 'The record id.']], 'required' => [$param], 'additionalProperties' => false,
        ], [
            'method' => 'DELETE', 'uri' => 'records/{'.$param.'}', 'route_name' => null, 'action' => 'A@d', 'path_params' => [$param], 'query_params' => [], 'body_params' => [], 'auth_guards' => [],
            'soft_delete' => ['model' => 'M', 'param' => $param],
        ], ['source' => 'developer_modified', 'fields' => ['destructive_signoff'], 'forced' => false, 'destructive_signoff' => ['reason' => 'x', 'evidence_digest' => 'sha256:0', 'tests' => true, 'model' => 'M']], 'destructive', true);
    }

    /**
     * @param  list<ToolDefinition>  $tools
     * @return list<string>
     */
    private function names(array $tools): array
    {
        return array_map(static fn ($t): string => $t->name, $tools);
    }

    public function test_an_input_without_a_destructive_tool_is_returned_as_it_is(): void
    {
        $tools = [$this->read('order_list', 'List orders.'), $this->read('profile', 'Show the profile.')];

        self::assertSame($tools, (new ToolRanker)->matching($tools, [Message::user('hi')]));
    }

    public function test_only_a_matching_user_message_keeps_it(): void
    {
        $tools = [$this->read('order_list', 'List orders.'), $this->destructive()];
        $ranker = new ToolRanker;

        self::assertSame(['order_list'], $this->names($ranker->matching($tools, [Message::user('hi')])));
        self::assertSame(['order_list'], $this->names($ranker->matching($tools, [])));
        self::assertSame(['order_list'], $this->names($ranker->matching($tools, [Message::user('   ')])));
        self::assertSame(['order_list', 'address_delete'], $this->names($ranker->matching($tools, [Message::user('Please delete my old address')])));
    }

    public function test_assistant_text_and_tool_results_never_match(): void
    {
        $tools = [$this->read('order_list', 'List orders.'), $this->destructive()];
        $messages = [
            Message::user('hi'),
            Message::assistant('I can delete an address.'),
            Message::assistantBlocks([['type' => 'tool_use', 'id' => 't', 'name' => 'address_delete', 'input' => ['address' => 1]]]),
            Message::toolResults([Message::toolResultBlock('t', 'delete address now', false)]),
        ];

        self::assertSame(['order_list'], $this->names((new ToolRanker)->matching($tools, $messages)));
    }

    public function test_only_the_context_window_of_user_messages_counts(): void
    {
        $tools = [$this->read('order_list', 'List orders.'), $this->destructive()];
        $ranker = new ToolRanker(['context_messages' => 2]);
        $messages = [Message::user('delete my address'), Message::assistant('ok'), Message::user('and then'), Message::assistant('ok'), Message::user('thanks')];

        // "delete my address" is the third-latest user message: outside a window of two.
        self::assertSame(['order_list'], $this->names($ranker->matching($tools, $messages)));
        self::assertSame(['order_list', 'address_delete'], $this->names((new ToolRanker(['context_messages' => 3]))->matching($tools, $messages)));
    }

    public function test_keywords_extend_the_match_and_each_tool_is_judged_alone(): void
    {
        $other = $this->destructive('note_delete', 'Remove a note. DESTRUCTIVE.', 'note');
        $tools = [$this->destructive(), $other];
        $ranker = new ToolRanker(['keywords' => ['address.delete' => ['احذف']]]);

        self::assertSame(['address_delete'], $this->names($ranker->matching($tools, [Message::user('احذف')])));
        self::assertSame(['address_delete'], $this->names($ranker->matching($tools, [Message::user('erase my address')])));
    }

    public function test_it_applies_without_ranking_and_ranking_never_adds_one_through_always_or_used_names(): void
    {
        $filler = [];
        for ($i = 0; $i < 6; $i++) {
            $filler[] = $this->read('tool_'.$i, 'A tool number '.$i.'.');
        }
        $tools = array_merge($filler, [$this->destructive()]);
        $ranker = new ToolRanker(['max_tools' => 3, 'always' => ['address.delete']]);
        $transcript = [
            Message::user('hi'),
            Message::assistantBlocks([['type' => 'tool_use', 'id' => 't', 'name' => 'address_delete', 'input' => []]]),
            Message::toolResults([Message::toolResultBlock('t', '{}', false)]),
            Message::user('thanks'),
        ];

        $matched = $ranker->matching($tools, $transcript);
        self::assertNotContains('address_delete', $this->names($matched));
        self::assertNotContains('address_delete', $this->names($ranker->rank($matched, $transcript)->tools));

        // Even if it reached rank() some other way, an always entry or a past call does not select it.
        self::assertNotContains('address_delete', $this->names($ranker->rank($tools, $transcript)->tools));
    }

    public function test_a_matching_tool_competes_on_its_score_and_is_never_zero_score_fill(): void
    {
        $filler = [];
        for ($i = 0; $i < 6; $i++) {
            $filler[] = $this->read('tool_'.$i, 'A tool number '.$i.'.');
        }
        $tools = array_merge($filler, [$this->destructive()]);
        $ranker = new ToolRanker(['max_tools' => 3]);

        $ranked = $ranker->rank($ranker->matching($tools, [Message::user('delete this address')]), [Message::user('delete this address')]);
        self::assertContains('address_delete', $this->names($ranked->tools));

        $ranked = $ranker->rank($tools, [Message::user('hello')]);
        self::assertNotContains('address_delete', $this->names($ranked->tools));
    }

    private function published(): ToolDefinition
    {
        return $this->destructive('address_delete', 'Delete one of your saved addresses. '.ToolDefinition::DESTRUCTIVE_MARKER.' proposes DELETE records/{address}; the Address is archived (soft-deleted) and can be restored by an administrator. Runs only after the user confirms with their password. Call it only when the user explicitly asked to delete this record.');
    }

    /**
     * @return list<string>
     */
    private function offered(ToolRanker $ranker, string $text): array
    {
        return $this->names($ranker->matching([$this->read('orders_list', 'List the orders of the current user'), $this->published()], [Message::user($text)]));
    }

    public function test_the_packages_own_description_text_never_offers_the_tool(): void
    {
        $ranker = new ToolRanker;

        foreach (['I forgot my password', 'please tell me the user record', 'how do I restore an old order', 'what is the one record I confirmed', 'hi'] as $text) {
            self::assertSame(['orders_list'], $this->offered($ranker, $text), $text);
        }
    }

    public function test_an_address_request_without_a_delete_word_does_not_offer_it(): void
    {
        self::assertSame(['orders_list'], $this->offered(new ToolRanker, 'show me my saved addresses'));
    }

    public function test_real_delete_requests_in_english_and_arabic_offer_it(): void
    {
        $ranker = new ToolRanker(['keywords' => ['address.delete' => ['عنوان', 'العنوان']]]);

        foreach (['Please delete my old address', 'remove the saved address', 'I want to ERASE an address', 'archive this address', 'احذف العنوان', 'امسح عنوان قديم', 'ازالة العنوان', 'أرشف هذا العنوان', 'شيل العنوان'] as $text) {
            self::assertSame(['orders_list', 'address_delete'], $this->offered($ranker, $text), $text);
        }
    }

    public function test_cancel_is_not_a_delete_word_unless_the_host_adds_it(): void
    {
        $description = 'Cancel a booking. '.ToolDefinition::DESTRUCTIVE_MARKER.' x';
        $tool = $this->destructive('booking_cancel', $description, 'booking');
        $messages = [Message::user('please cancel my booking')];

        self::assertSame([], (new ToolRanker)->matching([$tool], $messages));
        self::assertSame(['booking_cancel'], $this->names((new ToolRanker(['intent_terms' => ['cancel']]))->matching([$tool], $messages)));
    }

    public function test_the_intent_word_must_be_in_the_users_own_text_not_in_the_tool_or_the_assistant(): void
    {
        $tools = [$this->published()];
        $ranker = new ToolRanker(['keywords' => ['address.delete' => ['address']]]);

        self::assertSame([], $ranker->matching($tools, [Message::user('my address'), Message::assistant('I can delete it')]));
        self::assertSame(['address_delete'], $this->names($ranker->matching($tools, [Message::user('delete my address')])));
    }
}
