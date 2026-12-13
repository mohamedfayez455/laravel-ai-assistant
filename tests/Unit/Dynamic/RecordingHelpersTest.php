<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Dynamic;

use Fixtures\GatewayShop\Models\Order;
use Fixtures\GatewayShop\Models\User;
use MohamedFayez\AiAssistant\Dynamic\Recording\OwnershipProbe;
use MohamedFayez\AiAssistant\Dynamic\Recording\TestLocator;
use PHPUnit\Framework\TestCase;

final class RecordingHelpersTest extends TestCase
{
    public function test_locator_finds_this_test_in_a_real_backtrace(): void
    {
        $found = (new TestLocator)->locate($this->trace(), [dirname(__DIR__, 3)]);

        self::assertNotNull($found);
        self::assertSame(self::class, $found['class']);
        self::assertSame(__FUNCTION__, $found['method']);
        self::assertSame('tests/Unit/Dynamic/RecordingHelpersTest.php', $found['file']);
        self::assertGreaterThan(0, $found['line']);
    }

    /** Like `$this->get()`: a call made by the test object whose frame carries the test file and line. */
    private function trace(): array
    {
        return debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT);
    }

    public function test_locator_ignores_vendor_frames_and_files_outside_the_roots(): void
    {
        $locator = new TestLocator;
        $trace = [['object' => $this, 'file' => '/x/vendor/laravel/framework/Foo.php', 'line' => 3, 'function' => 'get']];

        self::assertNull($locator->locate($trace, ['/x']));
        self::assertNull($locator->locate([['object' => $this, 'file' => '/elsewhere/T.php', 'line' => 3, 'function' => 'get']], ['/x']));
        self::assertNull($locator->locate([['file' => '/x/tests/T.php', 'line' => 3, 'function' => 'get']], ['/x']));
    }

    public function test_locator_prefers_the_outermost_test_frame(): void
    {
        $trace = [
            ['object' => $this, 'file' => '/x/tests/Helper.php', 'line' => 10, 'function' => 'get'],
            ['object' => $this, 'file' => '/x/tests/OrderTest.php', 'line' => 41, 'function' => 'asAlice'],
            ['object' => $this, 'file' => '/x/vendor/phpunit/Runner.php', 'line' => 99, 'function' => 'runTest'],
        ];

        $found = (new TestLocator)->locate($trace, ['/x']);

        self::assertSame('tests/OrderTest.php', $found['file'] ?? null, 'the outermost non-vendor frame wins');
        self::assertSame(41, $found['line'] ?? null);
    }

    public function test_test_name_works_on_phpunit_10_name_and_phpunit_9_getname(): void
    {
        $locator = new TestLocator;
        $ten = new class
        {
            public function name(): string
            {
                return 'test_ten';
            }
        };
        $nine = new class
        {
            public function getName(bool $withDataSet = true): string
            {
                return $withDataSet ? 'test_nine with data set #0' : 'test_nine';
            }
        };

        self::assertSame('test_ten', $locator->nameOf($ten));
        self::assertSame('test_nine', $locator->nameOf($nine));
    }

    public function test_relative_path_refuses_traversal(): void
    {
        $locator = new TestLocator;

        self::assertSame('tests/A.php', $locator->relative('/p/tests/A.php', ['/p']));
        self::assertNull($locator->relative('/p/../etc/passwd', ['/p']));
        self::assertNull($locator->relative('/q/tests/A.php', ['/p']));
    }

    public function test_ownership_probe_reads_raw_attributes_by_owner_column(): void
    {
        $probe = new OwnershipProbe;
        $actor = (new User)->forceFill(['id' => 5]);

        $mine = (new Order)->forceFill(['user_id' => 5]);
        $theirs = (new Order)->forceFill(['user_id' => 6]);
        $none = (new Order)->forceFill(['status' => 'x']);

        self::assertSame(['owner_column' => 'user_id', 'owned_by_actor' => true], $probe->probe($mine, $actor, ['owner_id', 'user_id']));
        self::assertSame(['owner_column' => 'user_id', 'owned_by_actor' => false], $probe->probe($theirs, $actor, ['user_id']));
        self::assertSame(['owner_column' => null, 'owned_by_actor' => null], $probe->probe($none, $actor, ['user_id']));
        self::assertSame(['owner_column' => null, 'owned_by_actor' => null], $probe->probe($mine, null, ['user_id']));
    }

    public function test_ownership_probe_compares_the_actors_own_model_by_key(): void
    {
        $probe = new OwnershipProbe;
        $actor = (new User)->forceFill(['id' => 5]);

        self::assertSame(['owner_column' => null, 'owned_by_actor' => true], $probe->probe((new User)->forceFill(['id' => 5]), $actor, ['user_id']));
        self::assertSame(['owner_column' => null, 'owned_by_actor' => false], $probe->probe((new User)->forceFill(['id' => 6]), $actor, ['user_id']));
    }

    public function test_ownership_probe_does_not_run_accessors_or_queries(): void
    {
        $model = new class extends Order
        {
            public function getUserIdAttribute($value): string
            {
                throw new \RuntimeException('accessor ran');
            }
        };
        $model->forceFill(['user_id' => 5]);

        $result = (new OwnershipProbe)->probe($model, (new User)->forceFill(['id' => 5]), ['user_id']);

        self::assertTrue($result['owned_by_actor']);
    }
}
