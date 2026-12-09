<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Tools\ToolNamer;
use PHPUnit\Framework\TestCase;

final class ToolNamerTest extends TestCase
{
    public function test_it_replaces_disallowed_characters(): void
    {
        $names = (new ToolNamer)->assign(['order.show', 'admin/order list', 'a-b_c']);

        self::assertSame(['order.show' => 'order_show', 'admin/order list' => 'admin_order_list', 'a-b_c' => 'a-b_c'], $names);
    }

    public function test_it_caps_length_at_64(): void
    {
        $name = (new ToolNamer)->assign([str_repeat('a', 100)])[str_repeat('a', 100)];

        self::assertSame(64, strlen($name));
    }

    public function test_collisions_get_numeric_suffixes_and_stay_within_the_limit(): void
    {
        $long = str_repeat('a', 70);
        $names = (new ToolNamer)->assign(['order.show', 'order_show', 'order-show', 'order show', $long, $long.'.x']);

        self::assertSame('order_show', $names['order.show']);
        self::assertSame('order_show_2', $names['order_show']);
        self::assertSame('order-show', $names['order-show']);
        self::assertSame('order_show_3', $names['order show']);
        self::assertSame(str_repeat('a', 64), $names[$long]);
        self::assertSame(str_repeat('a', 62).'_2', $names[$long.'.x']);
        self::assertSame(count($names), count(array_unique(array_map('strtolower', $names))));
    }

    public function test_names_are_unique_case_insensitively_and_never_empty(): void
    {
        $names = (new ToolNamer)->assign(['Order', 'order', '']);

        self::assertSame(['Order' => 'Order', 'order' => 'order_2', '' => 'tool'], $names);
    }

    public function test_every_name_matches_the_provider_rule(): void
    {
        foreach ((new ToolNamer)->assign(['é.ü', '../x', "a\nb", 'x y z']) as $name) {
            self::assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,64}$/', $name);
        }
    }
}
