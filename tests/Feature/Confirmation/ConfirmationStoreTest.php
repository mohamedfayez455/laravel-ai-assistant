<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Confirmation;

use Carbon\Carbon;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Support\Facades\Cache;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationSigner;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationStore;
use MohamedFayez\AiAssistant\Confirmation\PendingConfirmation;
use MohamedFayez\AiAssistant\Confirmation\WriteSummary;
use MohamedFayez\AiAssistant\Tests\TestCase;

/**
 * Store usability per cache store type, MAC'd JSON records with TTL, locks and the per-user index.
 */
final class ConfirmationStoreTest extends TestCase
{
    private const KEY = 'base64:c2VjcmV0LXNlY3JldC1zZWNyZXQtc2VjcmV0LTEyMzQ=';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ai-confirm-'.getmypid().'-'.uniqid('', true);
        is_dir($this->dir) || @mkdir($this->dir, 0755, true) || is_dir($this->dir) || throw new \RuntimeException('mkdir failed');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            is_dir($file) ? array_map('unlink', glob($file.'/*') ?: []) : @unlink($file);
            @rmdir($file);
        }
        @rmdir($this->dir);

        parent::tearDown();
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', self::KEY);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.stores.nothing', ['driver' => 'null']);
        $app['config']->set('cache.stores.files', ['driver' => 'file', 'path' => $this->dir]);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function store(array $config = [], bool $testing = true, ?string $key = self::KEY): ConfirmationStore
    {
        return new ConfirmationStore($this->app->make(Factory::class), new ConfirmationSigner($key), $config + ['prefix' => 'ai-assistant:confirmation:', 'ttl' => 600, 'retain' => 86400, 'lock_seconds' => 10], $testing);
    }

    private function confirmation(string $id = ''): PendingConfirmation
    {
        return new PendingConfirmation(
            $id !== '' ? $id : str_repeat('a', 32), 'order_update', 'order.update', 'th', 'mh', 'PATCH', 'orders/42', ['note' => 'Leave at door', 'order' => 42],
            ['class' => 'App\\User', 'id' => '7'], 'web', null, 'http://shop.test', null, 'Order update', 'PATCH orders/42 — note',
            [['name' => 'note', 'value' => 'Leave at door', 'description' => '']], 1_800_000_000, 1_800_000_600,
        );
    }

    private function raw(ConfirmationStore $store, string $id)
    {
        return Cache::get($store->key($id));
    }

    // ------------------------------------------------------------- usable()

    public function test_the_array_store_is_usable_only_in_the_testing_environment(): void
    {
        self::assertTrue($this->store()->usable());
        self::assertNull($this->store()->unusableReason());
        self::assertFalse($this->store([], false)->usable());
        self::assertStringContainsString('array cache store is per process', (string) $this->store([], false)->unusableReason());
    }

    public function test_the_null_store_is_never_usable_whatever_the_environment(): void
    {
        foreach ([true, false] as $testing) {
            $store = $this->store(['store' => 'nothing'], $testing);

            self::assertFalse($store->usable());
            self::assertStringContainsString('null cache store', (string) $store->unusableReason());
        }
    }

    public function test_the_file_store_is_usable_with_a_single_server_warning(): void
    {
        foreach ([true, false] as $testing) {
            $store = $this->store(['store' => 'files'], $testing);

            self::assertTrue($store->usable());
            self::assertStringContainsString('single server', (string) $store->warning());
        }

        self::assertNull($this->store()->warning(), 'no warning for the array store');
    }

    public function test_an_unknown_store_name_or_a_missing_key_is_unusable(): void
    {
        $unknown = $this->store(['store' => 'does-not-exist']);
        self::assertFalse($unknown->usable());
        self::assertStringContainsString('cannot be resolved', (string) $unknown->unusableReason());
        self::assertNull($unknown->warning());

        foreach ([null, ''] as $key) {
            $store = $this->store([], true, $key);
            self::assertFalse($store->usable());
            self::assertStringContainsString('app.key is empty', (string) $store->unusableReason());
        }
    }

    public function test_a_store_without_atomic_locks_is_unusable(): void
    {
        // A repository whose underlying store is neither null/array nor a LockProvider (the Store contract differs per Laravel version).
        $factory = new class implements Factory
        {
            public function store($name = null)
            {
                return new class
                {
                    public function getStore(): object
                    {
                        return new \stdClass;
                    }
                };
            }
        };

        $store = new ConfirmationStore($factory, new ConfirmationSigner(self::KEY), [], true);

        self::assertFalse($store->usable());
        self::assertStringContainsString('atomic locks', (string) $store->unusableReason());

        $opaque = new class implements Factory
        {
            public function store($name = null)
            {
                return new \stdClass;
            }
        };

        self::assertStringContainsString('cannot be inspected', (string) (new ConfirmationStore($opaque, new ConfirmationSigner(self::KEY), [], true))->unusableReason());
    }

    public function test_the_configured_default_store_is_used_when_no_name_is_set(): void
    {
        config()->set('cache.default', 'nothing');
        self::assertFalse($this->store()->usable());

        config()->set('cache.default', 'array');
        self::assertTrue($this->store()->usable());
    }

    public function test_the_container_store_follows_app_env_and_config(): void
    {
        $store = $this->app->make(ConfirmationStore::class);

        self::assertTrue($store->usable());
        self::assertNotSame($store, $this->app->make(ConfirmationStore::class), 'bound non-shared');

        config()->set('ai-assistant.confirmations.store', 'nothing');
        self::assertFalse($this->app->make(ConfirmationStore::class)->usable());
    }

    // --------------------------------------------------------------- records

    public function test_a_record_round_trips_encrypted_with_a_ttl(): void
    {
        $store = $this->store();
        $c = $this->confirmation();

        self::assertTrue($store->write($c, 100));

        $raw = $this->raw($store, $c->id);
        self::assertIsString($raw, 'a string, never a serialized object');
        self::assertStringStartsWith('e1.', $raw);
        self::assertNull(json_decode($raw, true), 'not readable JSON at rest');
        self::assertStringNotContainsString('Leave at door', $raw);
        self::assertStringNotContainsString('Leave at door', (string) base64_decode(substr($raw, 3)));
        self::assertStringNotContainsString('O:', $raw);

        $decoded = json_decode((string) (new ConfirmationSigner(self::KEY))->decrypt($raw, $c->id), true);
        self::assertSame(1, $decoded['v']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $decoded['mac']);

        $read = $store->read($c->id, $tampered);
        self::assertFalse($tampered);
        self::assertEquals($c, $read);

        Carbon::setTestNow(Carbon::now()->addSeconds(101));
        self::assertNull($store->read($c->id, $tampered));
        self::assertFalse($tampered, 'an expired cache entry is just absent');
    }

    public function test_two_writes_of_one_record_use_different_ivs(): void
    {
        $store = $this->store();
        $c = $this->confirmation();
        $store->write($c, 100);
        $first = $this->raw($store, $c->id);
        $store->write($c, 100);

        self::assertNotSame($first, $this->raw($store, $c->id));
    }

    public function test_only_a_pending_record_keeps_the_payload_and_field_values(): void
    {
        $store = $this->store();
        $signer = new ConfirmationSigner(self::KEY);

        foreach (['in_flight', 'completed', 'cancelled', 'expired', 'invalidated'] as $state) {
            $c = $this->confirmation()->with(['state' => $state, 'result' => ['ok' => true, 'status' => 'executed'], 'performed' => $state === 'completed' ? 'yes' : null]);
            self::assertTrue($store->write($c, 100));

            $plain = (string) $signer->decrypt((string) $this->raw($store, $c->id), $c->id);
            self::assertStringNotContainsString('Leave at door', $plain, $state);
            $record = json_decode($plain, true);
            self::assertSame([], $record['payload'], $state);
            self::assertTrue($record['redacted'], $state);
            self::assertSame(['note'], array_column($record['fields'], 'name'));
            self::assertNull($record['fields'][0]['value']);
            self::assertSame($c->payloadSha256(), $record['payload_sha256'], 'the digest of the real payload is kept');
            self::assertSame($signer->payloadHmac($c->canonicalPayload()), $record['payload_hmac']);
            self::assertSame('Order update', $record['title']);
            self::assertSame(['ok' => true, 'status' => 'executed'], $record['result']);

            $read = $store->read($c->id, $tampered);
            self::assertFalse($tampered, $state);
            self::assertSame($state, $read->state);
            self::assertSame([], $read->payload);
            self::assertSame($c->payloadSha256(), $read->payloadSha256());
        }
    }

    public function test_a_redacted_record_that_claims_to_be_pending_or_to_hold_values_is_refused(): void
    {
        $store = $this->store();
        $signer = new ConfirmationSigner(self::KEY);
        $c = $this->confirmation();

        foreach ([['state' => 'pending', 'payload' => []], ['state' => 'completed', 'payload' => ['note' => 'x']]] as $changes) {
            $record = $c->with(['redacted' => true])->toRecord();
            $record = $changes + $record;
            Cache::put($store->key($c->id), $signer->encrypt((string) json_encode($signer->seal($record)), $c->id), 100);

            self::assertNull($store->read($c->id, $tampered));
            self::assertTrue($tampered);
        }
    }

    public function test_a_missing_or_malformed_id_reads_as_not_found(): void
    {
        $store = $this->store();

        foreach ([str_repeat('b', 32), 'short', str_repeat('A', 32), '../etc/passwd', ''] as $id) {
            self::assertNull($store->read($id, $tampered), $id);
            self::assertFalse($tampered, $id);
        }
    }

    public function test_a_tampered_record_reads_as_not_found_and_is_flagged(): void
    {
        $store = $this->store();
        $signer = new ConfirmationSigner(self::KEY);
        $c = $this->confirmation();
        $store->write($c, 100);
        $good = (string) $this->raw($store, $c->id);
        $plain = (string) $signer->decrypt($good, $c->id);

        $edited = json_decode($plain, true);
        $edited['payload']['note'] = 'Leave with the neighbour';
        $swapped = json_decode($plain, true);
        $swapped['state'] = 'completed';

        $other = $this->confirmation(str_repeat('c', 32));
        $store->write($other, 100);
        $otherRecord = (string) $this->raw($store, $other->id);

        $raw = (string) base64_decode(substr($good, 3));
        $flip = static fn (int $at): string => 'e1.'.base64_encode(substr($raw, 0, $at).chr(ord($raw[$at]) ^ 1).substr($raw, $at + 1));

        foreach ([
            // valid ciphertext of an edited record: the MAC inside still catches it
            'edited payload' => $signer->encrypt((string) json_encode($edited), $c->id),
            'edited state' => $signer->encrypt((string) json_encode($swapped), $c->id),
            'mac stripped' => $signer->encrypt((string) json_encode(array_diff_key(json_decode($plain, true), ['mac' => 1])), $c->id),
            'record of another id under this key' => $otherRecord,
            'flipped ciphertext bit' => $flip(40),
            'flipped tag bit' => $flip(15),
            'flipped iv bit' => $flip(2),
            'truncated' => substr($good, 0, 30),
            'junk' => 'not json at all',
            'plain json record (no encryption)' => $plain,
            'json scalar' => '"just a string"',
            'php serialized' => serialize(['id' => $c->id]),
        ] as $label => $value) {
            Cache::put($store->key($c->id), $value, 100);

            self::assertNull($store->read($c->id, $tampered), $label);
            self::assertTrue($tampered, $label);
        }

        Cache::put($store->key($c->id), ['an' => 'array'], 100);
        self::assertNull($store->read($c->id, $tampered));
        self::assertTrue($tampered);
    }

    public function test_a_record_written_with_another_app_key_is_not_found(): void
    {
        $c = $this->confirmation();
        $this->store()->write($c, 100);

        $rotated = $this->store([], true, 'base64:b3RoZXI=');
        self::assertNull($rotated->read($c->id, $tampered));
        self::assertTrue($tampered);
    }

    public function test_the_prefix_and_forget(): void
    {
        $store = $this->store(['prefix' => 'custom:']);
        $c = $this->confirmation();
        $store->write($c, 100);

        self::assertSame('custom:'.$c->id, $store->key($c->id));
        self::assertNotNull(Cache::get('custom:'.$c->id));
        $store->forget($c->id);
        self::assertNull(Cache::get('custom:'.$c->id));
    }

    public function test_a_failing_cache_write_reports_false(): void
    {
        config()->set('cache.stores.broken', ['driver' => 'broken']);
        Cache::extend('broken', fn ($app) => throw new \RuntimeException('cache is down'));

        self::assertFalse($this->store(['store' => 'broken'])->write($this->confirmation(), 100));
    }

    // ----------------------------------------------------------------- locks

    public function test_the_per_confirmation_lock_is_exclusive_and_releasable(): void
    {
        $store = $this->store();
        $id = str_repeat('d', 32);

        $first = $store->lock($id);
        self::assertTrue($first->get());
        self::assertFalse($store->lock($id)->get(), 'a second non-blocking claim must fail while the first holds it');
        self::assertTrue($store->lock(str_repeat('e', 32))->get(), 'another confirmation is independent');

        $first->release();
        self::assertTrue($store->lock($id)->get());
    }

    // ----------------------------------------------------------------- index

    public function test_the_owner_index_is_keyed_by_class_id_guard_and_tenant(): void
    {
        $store = $this->store();
        $keys = [
            $store->ownerKey('App\\User', '7', 'web', null),
            $store->ownerKey('App\\User', '7', 'web', 'acme'),
            $store->ownerKey('App\\User', '7', 'api', null),
            $store->ownerKey('App\\User', '8', 'web', null),
            $store->ownerKey('App\\Admin', '7', 'web', null),
        ];

        self::assertCount(5, array_unique($keys));
        self::assertSame($store->ownerKey('App\\User', '7', 'web', null), $keys[0]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $keys[0]);
    }

    public function test_the_index_is_updated_under_its_own_lock_and_is_mac_protected(): void
    {
        $store = $this->store();
        $owner = $store->ownerKey('App\\User', '7', 'web', null);
        $a = str_repeat('a', 32);
        $b = str_repeat('b', 32);

        self::assertSame([], $store->indexEntries($owner));
        self::assertTrue($store->updateIndex($owner, static fn (array $entries): array => array_merge($entries, [['id' => $a, 'expires_at' => 1000]])));
        self::assertTrue($store->updateIndex($owner, static fn (array $entries): array => array_merge($entries, [['id' => $b, 'expires_at' => 2000]])));
        self::assertSame([['id' => $a, 'expires_at' => 1000], ['id' => $b, 'expires_at' => 2000]], $store->indexEntries($owner));

        // Pruning is the caller's mutate function.
        $store->updateIndex($owner, static fn (array $entries): array => array_filter($entries, static fn (array $e): bool => $e['expires_at'] > 1500));
        self::assertSame([['id' => $b, 'expires_at' => 2000]], $store->indexEntries($owner));

        // The key of the index is the prefixed owner hash.
        $raw = (string) Cache::get('ai-assistant:confirmation:owner:'.$owner);
        $data = json_decode($raw, true);
        self::assertSame('owner_index', $data['kind']);

        $data['entries'][] = ['id' => $a, 'expires_at' => 9999];
        Cache::put('ai-assistant:confirmation:owner:'.$owner, json_encode($data), 100);
        self::assertSame([], $store->indexEntries($owner), 'a forged index reads as empty');

        Cache::put('ai-assistant:confirmation:owner:'.$owner, 'junk', 100);
        self::assertSame([], $store->indexEntries($owner));
    }

    public function test_the_index_is_not_written_when_its_lock_is_held_or_the_mutation_fails(): void
    {
        $store = $this->store();
        $owner = $store->ownerKey('App\\User', '7', 'web', null);
        $a = str_repeat('a', 32);
        $store->updateIndex($owner, static fn (array $entries): array => [['id' => $a, 'expires_at' => 1000]]);

        $held = $this->app->make(Factory::class)->store()->getStore()->lock('ai-assistant:confirmation:owner:'.$owner.':lock', 10);
        self::assertTrue($held->get());
        self::assertFalse($store->updateIndex($owner, static fn (array $entries): array => []));
        self::assertSame([['id' => $a, 'expires_at' => 1000]], $store->indexEntries($owner));
        $held->release();

        self::assertFalse($store->updateIndex($owner, static function (array $entries): array {
            throw new \RuntimeException('boom');
        }));
        self::assertSame([['id' => $a, 'expires_at' => 1000]], $store->indexEntries($owner));
        // The lock is released after a failure.
        self::assertTrue($store->updateIndex($owner, static fn (array $entries): array => []));
    }

    public function test_the_store_holds_no_static_state(): void
    {
        foreach ([ConfirmationStore::class, ConfirmationSigner::class, PendingConfirmation::class, WriteSummary::class] as $class) {
            self::assertSame([], (new \ReflectionClass($class))->getStaticProperties(), $class);
        }
    }
}
