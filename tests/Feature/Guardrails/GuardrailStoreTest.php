<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Guardrails;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Filesystem\Filesystem;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\StoreFailure;
use MohamedFayez\AiAssistant\Guardrails\GuardrailConfig;
use MohamedFayez\AiAssistant\Guardrails\GuardrailStore;
use MohamedFayez\AiAssistant\Tests\Support\FakeCacheFactory;
use MohamedFayez\AiAssistant\Tests\Support\FlakyStore;
use PHPUnit\Framework\TestCase;

final class GuardrailStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/ai-gstore-'.getmypid().'-'.uniqid('', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->dir);

        parent::tearDown();
    }

    private function store(FakeCacheFactory $factory, bool $testing = true): GuardrailStore
    {
        return new GuardrailStore($factory, new GuardrailConfig, $testing);
    }

    public function test_usability_follows_the_confirmation_store_spirit(): void
    {
        self::assertStringContainsString('null cache store', (string) $this->store(new FakeCacheFactory(new NullStore))->unusableReason());
        self::assertStringContainsString('per process', (string) $this->store(new FakeCacheFactory(new ArrayStore), false)->unusableReason());
        self::assertNull($this->store(new FakeCacheFactory(new ArrayStore), true)->unusableReason());
        self::assertNull($this->store(new FakeCacheFactory(new FileStore(new Filesystem, $this->dir)))->unusableReason());
    }

    public function test_an_unresolvable_store_is_unusable(): void
    {
        $factory = new class implements Factory
        {
            public function store($name = null)
            {
                throw new \InvalidArgumentException('Cache store [x] is not defined.');
            }
        };

        self::assertStringContainsString('cannot be resolved', (string) (new GuardrailStore($factory, new GuardrailConfig, true))->unusableReason());
        self::assertNull((new GuardrailStore($factory, new GuardrailConfig, true))->warning());
    }

    public function test_the_file_store_warns_about_single_servers(): void
    {
        self::assertStringContainsString('single server', (string) $this->store(new FakeCacheFactory(new FileStore(new Filesystem, $this->dir)))->warning());
        self::assertNull($this->store(new FakeCacheFactory(new ArrayStore))->warning());
    }

    public function test_the_protocol_creates_with_a_ttl_then_increments_and_refunds(): void
    {
        $store = $this->store(new FakeCacheFactory(new ArrayStore));

        self::assertSame(5, $store->increment('k', 5, 100));
        self::assertSame(12, $store->increment('k', 7, 100));
        $store->decrement('k', 2, 100);
        self::assertSame(10, $store->get('k'));
        $store->forget('k');
        self::assertSame(0, $store->get('k'));
    }

    public function test_a_refund_of_a_vanished_key_leaves_zero_with_a_ttl_not_a_negative_immortal_counter(): void
    {
        $array = new ArrayStore;
        $store = $this->store(new FakeCacheFactory($array));

        $store->decrement('gone', 40, 100);

        self::assertSame(0, $store->get('gone'));
        self::assertSame(0, $array->get('gone'));
        $entry = self::privateValue($array, 'storage')['gone'];
        self::assertGreaterThan(0, $entry['expiresAt'], 'the key expires');

        // A false from the store (Memcached, missing key) is handled the same way.
        $store->decrement('gone2', 1, 100);
        self::assertSame(0, $array->get('gone2'));
    }

    public function test_an_increment_that_returns_false_is_retried_once_then_fails(): void
    {
        $flaky = new FlakyStore;
        $store = $this->store(new FakeCacheFactory($flaky));

        $flaky->falseIncrements = 1;
        self::assertSame(3, $store->increment('k', 3, 100), 'evicted in between: one retry succeeds');

        $flaky->falseIncrements = 2;
        $this->expectException(StoreFailure::class);
        $store->increment('k2', 3, 100);
    }

    public function test_an_exception_from_the_store_is_a_store_failure(): void
    {
        $flaky = new FlakyStore;
        $flaky->failIncrement = true;

        $this->expectException(StoreFailure::class);
        $this->store(new FakeCacheFactory($flaky))->increment('k', 1, 100);
    }

    public function test_file_counters_are_correct_across_two_instances(): void
    {
        $a = $this->store(new FakeCacheFactory(new FileStore(new Filesystem, $this->dir)));
        $b = $this->store(new FakeCacheFactory(new FileStore(new Filesystem, $this->dir)));

        self::assertSame(10, $a->increment('shared', 10, 100));
        self::assertSame(15, $b->increment('shared', 5, 100));
        $a->decrement('shared', 3, 100);
        self::assertSame(12, $b->get('shared'));
    }

    public function test_the_rate_limiter_runs_over_the_same_store(): void
    {
        $limiter = $this->store(new FakeCacheFactory(new ArrayStore))->rateLimiter();

        self::assertSame(1, $limiter->hit('r', 60));
        self::assertSame(2, $limiter->hit('r', 60));
        self::assertGreaterThan(0, $limiter->availableIn('r'));
        $limiter->clear('r');
        self::assertSame(1, $limiter->hit('r', 60));
        self::assertInstanceOf(Repository::class, self::privateValue($limiter, 'cache'));
    }

    private static function privateValue(object $object, string $property): mixed
    {
        $reflection = new \ReflectionProperty($object, $property);
        $reflection->setAccessible(true); // required before PHP 8.1

        return $reflection->getValue($object);
    }
}
