<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Destructive;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use MohamedFayez\AiAssistant\Execution\DeleteSentinel;
use MohamedFayez\AiAssistant\Execution\Exceptions\HardDeleteBlocked;
use PHPUnit\Framework\TestCase;

/**
 * ADR 0015 §5 on a bare dispatcher: what the sentinel throws, counts, detects and removes.
 */
final class DeleteSentinelTest extends TestCase
{
    private Dispatcher $events;

    private DeleteSentinel $sentinel;

    protected function setUp(): void
    {
        $this->events = new Dispatcher;
        $this->sentinel = new DeleteSentinel(fn () => $this->events);
    }

    private function deleting(Model $model): void
    {
        $this->events->dispatch('eloquent.deleting: '.get_class($model), [$model]);
    }

    private function query(string $sql): void
    {
        $this->events->dispatch(new QueryExecuted($sql, [], 1.0, new Connection(new \PDO('sqlite::memory:'))));
    }

    public function test_nothing_is_registered_until_armed_and_the_listeners_are_inert_after(): void
    {
        $key = 'eloquent.deleting: '.SoftModel::class;
        self::assertFalse($this->events->hasListeners($key));
        self::assertFalse($this->events->hasListeners(QueryExecuted::class));

        $this->sentinel->arm(SoftModel::class, []);
        self::assertTrue($this->events->hasListeners($key));
        self::assertTrue($this->events->hasListeners(QueryExecuted::class));
        self::assertTrue($this->sentinel->armed());

        $this->sentinel->disarm();
        self::assertFalse($this->sentinel->armed());

        // Disarmed: events pass through untouched and record nothing.
        $this->deleting(new PlainModel);
        $this->query('delete from addresses');
        $this->sentinel->arm(SoftModel::class, []);
        self::assertNull($this->sentinel->disarm()['violation']);
    }

    public function test_a_hosts_own_wildcard_listeners_survive_every_arm_and_disarm(): void
    {
        $seen = [];
        $this->events->listen('eloquent.deleting:*', function () use (&$seen): void {
            $seen[] = 'star';
        });
        $this->events->listen('eloquent.deleting: *', function () use (&$seen): void {
            $seen[] = 'space-star';
        });
        $this->events->listen('Illuminate\\Database\\Events\\QueryExecuted*', function () use (&$seen): void {
            $seen[] = 'query-star';
        });
        $this->events->listen(QueryExecuted::class, function () use (&$seen): void {
            $seen[] = 'query';
        });

        for ($i = 0; $i < 2; $i++) {
            $this->sentinel->arm(SoftModel::class, []);
            $this->sentinel->disarm();
        }

        $this->deleting(new SoftModel);
        $this->query('select 1');

        sort($seen);
        self::assertSame(['query', 'query-star', 'space-star', 'star'], $seen);
    }

    public function test_listeners_are_installed_once_per_dispatcher_and_again_on_a_replaced_one(): void
    {
        $this->sentinel->arm(SoftModel::class, []);
        $this->sentinel->disarm();
        $this->sentinel->arm(SoftModel::class, []);
        $this->deleting(new SoftModel);

        try {
            $this->deleting(new SoftModel);
            self::fail('a second delete of the signed class is blocked exactly once per listener');
        } catch (HardDeleteBlocked) {
            // installed once: a duplicate listener would have counted two deletes for the first event
        }

        $state = $this->sentinel->disarm();
        self::assertSame('second_delete', $state['violation']['violation']);

        // A replaced dispatcher (Event::fake(), Octane) gets its own listeners.
        $current = $this->events;
        $sentinel = new DeleteSentinel(function () use (&$current) {
            return $current;
        });
        $sentinel->arm(SoftModel::class, []);
        $sentinel->disarm();
        $current = new Dispatcher;
        $sentinel->arm(SoftModel::class, []);

        $this->expectException(HardDeleteBlocked::class);
        $current->dispatch('eloquent.deleting: '.PlainModel::class, [new PlainModel]);
    }

    public function test_a_subclass_that_overrides_delete_is_blocked_and_a_plain_one_is_not(): void
    {
        $this->sentinel->arm(SoftModel::class, []);
        $this->deleting(new PlainSubModel);
        self::assertNull($this->sentinel->disarm()['violation']);

        $this->sentinel->arm(SoftModel::class, []);

        try {
            $this->deleting(new OverridingSubModel);
            self::fail('blocked');
        } catch (HardDeleteBlocked $e) {
            self::assertSame('subclass_override', $e->violation);
            self::assertSame(OverridingSubModel::class, $e->model);
        }

        self::assertSame('subclass_override', $this->sentinel->disarm()['violation']['violation']);
    }

    public function test_a_model_without_soft_deletes_is_blocked(): void
    {
        $this->sentinel->arm(SoftModel::class, []);

        try {
            $this->deleting(new PlainModel);
            self::fail('blocked');
        } catch (HardDeleteBlocked $e) {
            self::assertSame('non_soft_model', $e->violation);
            self::assertSame(PlainModel::class, $e->model);
        }

        $state = $this->sentinel->disarm();
        self::assertSame(['violation' => 'non_soft_model', 'table' => null, 'model' => PlainModel::class, 'blocked' => true], $state['violation']);
    }

    public function test_a_force_delete_is_blocked_and_a_soft_one_is_allowed(): void
    {
        $this->sentinel->arm(SoftModel::class, []);

        $this->deleting(new SoftModel);
        $this->sentinel->disarm();

        $this->sentinel->arm(SoftModel::class, []);
        $forced = new SoftModel;
        $forced->setForceDeleting(true);

        try {
            $this->deleting($forced);
            self::fail('blocked');
        } catch (HardDeleteBlocked $e) {
            self::assertSame('force_delete', $e->violation);
        }
    }

    public function test_the_second_delete_of_the_signed_class_is_blocked_and_other_soft_models_are_counted(): void
    {
        $this->sentinel->arm(SoftModel::class, []);

        $this->deleting(new SoftModel);
        $this->deleting(new OtherSoftModel);
        $this->deleting(new OtherSoftModel);

        try {
            $this->deleting(new SoftModel);
            self::fail('blocked');
        } catch (HardDeleteBlocked $e) {
            self::assertSame('second_delete', $e->violation);
        }

        $state = $this->sentinel->disarm();
        self::assertSame([OtherSoftModel::class => 2], $state['cascaded']);
        self::assertSame('second_delete', $state['violation']['violation']);
    }

    public function test_a_sql_delete_is_detected_after_the_fact_and_ignored_tables_are_skipped(): void
    {
        $this->sentinel->arm(SoftModel::class, ['Sessions', 'cache']);

        $this->query('update "addresses" set "deleted_at" = ?');
        $this->query('select * from "addresses"');
        $this->query('delete from "sessions" where "id" = ?');
        $this->query('delete from `cache` where `key` = ?');
        self::assertNull($this->sentinel->disarm()['violation']);

        $this->sentinel->arm(SoftModel::class, ['sessions']);
        $this->query('delete from "addresses" where "id" = ?');
        $this->query('delete from "notes" where "id" = ?');
        $state = $this->sentinel->disarm();

        // Detected, never thrown; the first violation is the one kept.
        self::assertSame(['violation' => 'sql_delete', 'table' => 'addresses', 'model' => null, 'blocked' => false], $state['violation']);
    }

    public function test_a_delete_whose_table_cannot_be_read_counts(): void
    {
        $this->sentinel->arm(SoftModel::class, ['sessions']);
        $this->query('delete from');

        self::assertSame('sql_delete', $this->sentinel->disarm()['violation']['violation']);
    }

    public function test_the_state_is_cleared_between_dispatches(): void
    {
        $this->sentinel->arm(SoftModel::class, []);
        $this->query('delete from "addresses"');
        self::assertNotNull($this->sentinel->disarm()['violation']);

        $this->sentinel->arm(SoftModel::class, []);
        $this->deleting(new SoftModel);
        $state = $this->sentinel->disarm();

        self::assertNull($state['violation']);
        self::assertSame([], $state['cascaded']);
    }

    public function test_a_hosts_listener_for_the_same_events_survives_disarming(): void
    {
        $seen = 0;
        $this->events->listen('eloquent.deleting: *', function () use (&$seen): void {
            $seen++;
        });
        $this->events->listen(QueryExecuted::class, function () use (&$seen): void {
            $seen++;
        });

        $this->sentinel->arm(SoftModel::class, []);
        $this->sentinel->disarm();
        $this->deleting(new SoftModel);
        $this->query('select 1');

        self::assertSame(2, $seen);
    }
}

class SoftModel extends Model
{
    use SoftDeletes;

    public function setForceDeleting(bool $on): void
    {
        $this->forceDeleting = $on;
    }
}

class OtherSoftModel extends Model
{
    use SoftDeletes;
}

class PlainModel extends Model {}

class PlainSubModel extends SoftModel {}

class OverridingSubModel extends SoftModel
{
    public function delete()
    {
        return parent::forceDelete();
    }
}
