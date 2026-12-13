<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Dynamic;

use MohamedFayez\AiAssistant\Dynamic\Recording\QueryClassifier;
use PHPUnit\Framework\TestCase;

final class QueryClassifierTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    private function statements(): array
    {
        return [
            'plain select' => ['select * from "orders" where "user_id" = ?', 'select', ['orders']],
            'backticks and join' => ['select `o`.* from `orders` as `o` inner join `users` on `users`.`id` = `o`.`user_id`', 'select', ['orders', 'users']],
            'bracket quoting' => ['SELECT * FROM [dbo].[orders] WHERE [id] = ?', 'select', ['orders']],
            'schema prefix' => ['select * from "public"."orders"', 'select', ['orders']],
            'insert' => ['insert into "orders" ("user_id") values (?)', 'insert', ['orders']],
            'update' => ['update `orders` set `status` = ? where `id` = ?', 'update', ['orders']],
            'delete' => ['delete from "orders" where "id" = ?', 'delete', ['orders']],
            'replace is a write' => ['replace into orders (id) values (?)', 'insert', ['orders']],
            'upsert on conflict' => ['insert into "orders" ("id","total") values (?, ?) on conflict ("id") do update set "total" = excluded."total"', 'insert', ['orders']],
            'upsert on duplicate key' => ['insert into `orders` (`id`) values (?) on duplicate key update `total` = values(`total`)', 'insert', ['orders']],
            'for update lock' => ['select * from orders where id = ? for update', 'select', ['orders']],
            'cte select' => ['with recent as (select * from orders where total > ?) select * from recent join users on users.id = recent.user_id', 'select', ['orders', 'users']],
            'cte write' => ['with moved as (select id from orders) delete from archive where id in (select id from moved)', 'delete', ['archive', 'orders']],
            'subquery' => ['select * from (select * from orders) as o', 'select', ['orders']],
            'pragma' => ['PRAGMA foreign_keys = ON', 'other', []],
            'ddl' => ['create table "x" ("id" integer)', 'other', []],
            'comment and literal' => ["/* from secrets */ select * from orders where note = 'from users' -- from sessions", 'select', ['orders']],
            'multiline' => ["select *\n  from orders\n where id = ?", 'select', ['orders']],
        ];
    }

    public function test_verb_and_tables(): void
    {
        // A loop instead of a data provider: the suite must run on PHPUnit 9.5 to 12.
        foreach ($this->statements() as $label => [$sql, $verb, $tables]) {
            $result = (new QueryClassifier)->classify($sql, [], null);

            self::assertSame($verb, $result['verb'], $label);
            self::assertSame($tables, $result['tables'], $label);
        }
    }

    public function test_actor_bound_is_a_boolean_and_never_leaks_values(): void
    {
        $classifier = new QueryClassifier;

        self::assertTrue($classifier->classify('select * from orders where user_id = ?', [42], 42)['actor_bound']);
        self::assertTrue($classifier->classify('select * from orders where user_id = ?', ['42'], 42)['actor_bound']);
        self::assertFalse($classifier->classify('select * from orders where user_id = ?', [7], 42)['actor_bound']);
        self::assertFalse($classifier->classify('select * from orders where user_id = ?', [42], null)['actor_bound']);
        self::assertSame(['verb', 'tables', 'actor_bound'], array_keys($classifier->classify('select 1', [42], 42)));
    }

    public function test_actor_bound_only_counts_bindings_compared_to_an_owner_column_in_the_where(): void
    {
        $classifier = new QueryClassifier;
        $bound = static fn (string $sql, array $bindings, array $columns = ['user_id']): bool => $classifier->classify($sql, $bindings, 1, $columns)['actor_bound'];

        self::assertFalse($bound('select * from orders where id = ? limit ?', [5, 1]), 'a limit of 1 is not the actor');
        self::assertFalse($bound('select * from orders where id = ?', [1]), 'the primary key is not an owner column');
        self::assertFalse($bound('update orders set user_id = ? where id = ?', [1, 9]), 'SET is not a WHERE comparison');
        self::assertFalse($bound('insert into orders (user_id) values (?)', [1]));
        self::assertFalse($bound('select * from orders where status = ?', [1]));
        self::assertTrue($bound('select * from "orders" where "orders"."user_id" = ? limit ?', [1, 5]));
        self::assertTrue($bound('select * from orders where status = ? and `owner_id` in (?, ?)', ['open', 9, 1], ['owner_id']));
        self::assertFalse($bound('select * from orders where user_id = ?', [1], ['owner_id']));
    }

    public function test_table_extraction_ignores_quoted_literals_and_gives_up_cleanly(): void
    {
        $classifier = new QueryClassifier;

        self::assertSame(['orders'], $classifier->tables('select "x from secrets" as a from "orders" where note = "join users"'));
        self::assertSame(['orders'], $classifier->tables("select * from orders where a = 'from users' and b = \"into t\""));

        // preg_replace() fails on this input (JIT stack or backtrack limit): no tables and an "other" verb, never a guess.
        $previous = ini_set('pcre.backtrack_limit', '10');
        try {
            $sql = "select * from orders where note = '".str_repeat('a', 200000)."'";
            self::assertSame([], $classifier->tables($sql));
            self::assertSame('other', $classifier->verb($sql));
        } finally {
            ini_set('pcre.backtrack_limit', (string) $previous);
        }
    }
}
