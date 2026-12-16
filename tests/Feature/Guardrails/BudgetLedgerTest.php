<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Guardrails;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Carbon;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Guardrails\BudgetLedger;
use MohamedFayez\AiAssistant\Guardrails\DayClock;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\BudgetRefused;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\StoreFailure;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\TenantUnresolved;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\UserUnidentified;
use MohamedFayez\AiAssistant\Guardrails\GuardrailConfig;
use MohamedFayez\AiAssistant\Guardrails\GuardrailStore;
use MohamedFayez\AiAssistant\Guardrails\UsageScope;
use MohamedFayez\AiAssistant\Tests\Support\FakeCacheFactory;
use MohamedFayez\AiAssistant\Tests\Support\FlakyStore;
use MohamedFayez\AiAssistant\Tests\Support\OtherUser;
use PHPUnit\Framework\TestCase;

/**
 * Reserve / commit / release, scopes and day boundaries of the budget ledger (ADR 0014 sections 2 and 4).
 */
final class BudgetLedgerTest extends TestCase
{
    private FlakyStore $cache;

    private FakeCacheFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-05-10 12:00:00', 'UTC'));
        $this->cache = new FlakyStore;
        $this->factory = new FakeCacheFactory($this->cache);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $budgets
     */
    private function ledger(array $budgets, ?TenantResolver $tenants = null): BudgetLedger
    {
        $config = new GuardrailConfig([], $budgets);

        return new BudgetLedger(new GuardrailStore($this->factory, $config, true), $config, new DayClock($config->timezone()), $tenants ?? $this->tenants('acme'));
    }

    private function tenants(?string $key, bool $throw = false): TenantResolver
    {
        return new class($key, $throw) implements TenantResolver
        {
            public int $calls = 0;

            public function __construct(private ?string $key, private bool $throw) {}

            public function resolve(AuthContext $ctx): ?string
            {
                $this->calls++;

                if ($this->throw) {
                    throw new \RuntimeException('boom');
                }

                return $this->key;
            }
        };
    }

    private function ctx(int $id = 1, ?string $guard = null): GuardAuthContext
    {
        return GuardAuthContext::for(new GenericUser(['id' => $id]), $guard);
    }

    /**
     * @return array<string, UsageScope>
     */
    private function byKind(BudgetLedger $ledger, ?GuardAuthContext $ctx = null): array
    {
        $out = [];
        foreach ($ledger->scopesFor($ctx ?? $this->ctx()) as $scope) {
            $out[$scope->kind] = $scope;
        }

        return $out;
    }

    public function test_reservations_are_atomic_increments_and_never_admit_more_than_the_limit(): void
    {
        $ledger = $this->ledger(['per_user_daily' => 1000]);
        $scopes = $ledger->scopesFor($this->ctx());

        // Two chats of one user in parallel: reserve A, reserve B, commit B, commit A.
        $a = $ledger->reserve($scopes, 600);
        try {
            $ledger->reserve($scopes, 600);
            self::fail('The second reservation must be refused while the first one is open.');
        } catch (BudgetRefused $e) {
            self::assertSame('user', $e->scope->kind);
        }
        self::assertSame(600, $ledger->used($scopes[0]), 'a refused reservation leaves no trace');

        $b = $ledger->reserve($scopes, 400);
        self::assertSame(1000, $ledger->used($scopes[0]));

        $ledger->commit($b, 100);
        $ledger->commit($a, 300);
        self::assertSame(400, $ledger->used($scopes[0]));
    }

    public function test_commit_refunds_and_surcharges_and_a_counter_can_end_above_its_limit(): void
    {
        $ledger = $this->ledger(['per_user_daily' => 1000]);
        $scopes = $ledger->scopesFor($this->ctx());

        $r = $ledger->reserve($scopes, 800);
        $ledger->commit($r, 200);
        self::assertSame(200, $ledger->used($scopes[0]));

        $r = $ledger->reserve($scopes, 700);
        $ledger->commit($r, 1500);
        self::assertSame(1700, $ledger->used($scopes[0]));
        self::assertNotNull($ledger->exhausted($scopes));

        $this->expectException(BudgetRefused::class);
        $ledger->reserve($scopes, 1);
    }

    public function test_release_restores_the_counter_exactly(): void
    {
        $ledger = $this->ledger(['per_user_daily' => 1000, 'global_daily' => 5000]);
        $scopes = $ledger->scopesFor($this->ctx());

        $ledger->commit($ledger->reserve($scopes, 300), 300);
        $r = $ledger->reserve($scopes, 500);
        self::assertSame(800, $ledger->used($scopes[0]));

        $ledger->release($r);
        foreach ($scopes as $scope) {
            self::assertSame(300, $ledger->used($scope));
        }
    }

    public function test_a_partially_refused_multi_scope_reservation_rolls_every_scope_back(): void
    {
        $ledger = $this->ledger(['per_user_daily' => 1000, 'per_tenant_daily' => 1000, 'global_daily' => 1200]);
        $alice = $ledger->scopesFor($this->ctx(1));
        $bob = $ledger->scopesFor($this->ctx(2));

        self::assertSame(['user', 'tenant', 'global'], array_map(static fn ($s) => $s->kind, $alice));

        $ledger->commit($ledger->reserve($alice, 700), 700);

        // Bob: user ok (600 <= 1000), tenant over (700 + 600 > 1000): refused at the tenant scope; user must roll back.
        try {
            $ledger->reserve($bob, 600);
            self::fail('expected a refusal');
        } catch (BudgetRefused $e) {
            self::assertSame('tenant', $e->scope->kind);
        }

        self::assertSame(0, $ledger->used($bob[0]), 'Bob user counter restored');
        self::assertSame(700, $ledger->used($bob[1]), 'tenant counter restored');
        self::assertSame(700, $ledger->used($bob[2]), 'global counter restored');

        // Global refusal after user and tenant passed (a new day, so the counters above do not count).
        Carbon::setTestNow(Carbon::parse('2026-05-11 12:00:00', 'UTC'));
        $ledger2 = $this->ledger(['per_user_daily' => 1000, 'per_tenant_daily' => 5000, 'global_daily' => 800]);
        $s = $ledger2->scopesFor($this->ctx(3));
        $ledger2->commit($ledger2->reserve($s, 500), 500);
        try {
            $ledger2->reserve($ledger2->scopesFor($this->ctx(4)), 400);
            self::fail('expected a refusal');
        } catch (BudgetRefused $e) {
            self::assertSame('global', $e->scope->kind);
        }
        foreach ($ledger2->scopesFor($this->ctx(4)) as $scope) {
            self::assertSame($scope->kind === 'user' ? 0 : 500, $ledger2->used($scope));
        }
    }

    public function test_tenants_are_isolated_and_the_global_scope_is_shared(): void
    {
        $acme = $this->ledger(['per_tenant_daily' => 1000, 'global_daily' => 1500, 'per_user_daily' => 0], $this->tenants('acme'));
        $beta = $this->ledger(['per_tenant_daily' => 1000, 'global_daily' => 1500, 'per_user_daily' => 0], $this->tenants('beta'));

        $acme->commit($acme->reserve($acme->scopesFor($this->ctx(1)), 1000), 1000);

        try {
            $acme->reserve($acme->scopesFor($this->ctx(2)), 1);
            self::fail('acme is exhausted');
        } catch (BudgetRefused $e) {
            self::assertSame('tenant', $e->scope->kind);
            self::assertSame('shared', $e->scope->exposed());
        }

        // beta is unaffected by acme's tenant counter, but both share the global counter.
        $r = $beta->reserve($beta->scopesFor($this->ctx(3)), 500);
        $beta->commit($r, 500);
        try {
            $beta->reserve($beta->scopesFor($this->ctx(3)), 1);
            self::fail('global is exhausted');
        } catch (BudgetRefused $e) {
            self::assertSame('global', $e->scope->kind);
            self::assertSame('shared', $e->scope->exposed());
        }
    }

    public function test_the_tenant_resolver_is_only_called_for_a_tenant_budget_and_failures_are_unresolved(): void
    {
        $spy = $this->tenants('acme');
        $this->ledger(['per_user_daily' => 100, 'global_daily' => 100], $spy)->scopesFor($this->ctx());
        self::assertSame(0, $spy->calls, 'no tenant budget: the host resolver is never invoked');

        $null = $this->ledger(['per_tenant_daily' => 100, 'per_user_daily' => 0], $this->tenants(null));
        self::assertSame([], $null->scopesFor($this->ctx()), 'a null tenant has no tenant scope');

        foreach ([$this->tenants(null, true), $this->tenants('bad key!'), $this->tenants('a..b')] as $resolver) {
            try {
                $this->ledger(['per_tenant_daily' => 100], $resolver)->scopesFor($this->ctx());
                self::fail('expected TenantUnresolved');
            } catch (TenantUnresolved) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_the_user_identity_is_class_and_id_not_the_guard_and_not_the_tenant(): void
    {
        $a = $this->ledger(['per_user_daily' => 1000], $this->tenants('acme'));
        $b = $this->ledger(['per_user_daily' => 1000], $this->tenants('beta'));

        $web = $this->byKind($a, $this->ctx(1, 'web'))['user'];
        $api = $this->byKind($b, $this->ctx(1, 'api'))['user'];
        self::assertSame($web->counterKey('2026-05-10'), $api->counterKey('2026-05-10'));

        $other = UsageScope::userHash(new OtherUser(['id' => 1]));
        self::assertNotSame($web->keyHash, $other, 'two user classes with the same id are two users');
        self::assertNotSame($web->keyHash, $this->byKind($a, $this->ctx(2))['user']->keyHash);
    }

    public function test_keys_are_hashed_prefixed_and_carry_the_day(): void
    {
        $scope = $this->byKind($this->ledger(['per_tenant_daily' => 10]), $this->ctx())['tenant'];

        self::assertSame('ai-assistant:guardrails:b:tenant:2026-05-10:'.hash('sha256', 'tenant|acme'), $scope->counterKey('2026-05-10'));
        self::assertSame($scope->counterKey('2026-05-10').':cost', $scope->costKey('2026-05-10'));
        self::assertSame('ai-assistant:guardrails:b:global:2026-05-10:global', $this->byKind($this->ledger(['global_daily' => 10]))['global']->counterKey('2026-05-10'));

        // A tenant key that looks like a prefix or contains separators cannot collide with another scope's key.
        self::assertNotSame(UsageScope::tenantHash('acme'), UsageScope::tenantHash('acme:b:user'));
    }

    public function test_a_new_day_is_a_new_counter(): void
    {
        $ledger = $this->ledger(['per_user_daily' => 1000]);
        $scopes = $ledger->scopesFor($this->ctx());

        Carbon::setTestNow(Carbon::parse('2026-05-10 23:59:00', 'UTC'));
        $ledger->commit($ledger->reserve($scopes, 1000), 1000);
        self::assertNotNull($ledger->exhausted($scopes));

        Carbon::setTestNow(Carbon::parse('2026-05-11 00:00:01', 'UTC'));
        self::assertNull($ledger->exhausted($scopes));
        self::assertSame(0, $ledger->used($scopes[0]));
        self::assertSame(1000, $ledger->used($scopes[0], '2026-05-10'));
    }

    public function test_a_call_that_straddles_midnight_is_charged_to_the_day_it_was_reserved_on(): void
    {
        $ledger = $this->ledger(['per_user_daily' => 5000]);
        $scopes = $ledger->scopesFor($this->ctx());

        Carbon::setTestNow(Carbon::parse('2026-05-10 23:59:59', 'UTC'));
        $r = $ledger->reserve($scopes, 2000);

        Carbon::setTestNow(Carbon::parse('2026-05-11 00:00:05', 'UTC'));
        $ledger->commit($r, 700);

        self::assertSame(700, $ledger->used($scopes[0], '2026-05-10'));
        self::assertSame(0, $ledger->used($scopes[0], '2026-05-11'));
    }

    public function test_riyadh_days_roll_over_at_21_00_utc(): void
    {
        $ledger = $this->ledger(['per_user_daily' => 100, 'timezone' => 'Asia/Riyadh']);
        $scopes = $ledger->scopesFor($this->ctx());

        Carbon::setTestNow(Carbon::parse('2026-05-10 20:59:00', 'UTC'));
        $ledger->commit($ledger->reserve($scopes, 100), 100);
        self::assertNotNull($ledger->exhausted($scopes));

        Carbon::setTestNow(Carbon::parse('2026-05-10 21:00:01', 'UTC'));
        self::assertNull($ledger->exhausted($scopes));
    }

    public function test_a_reset_during_a_chat_then_a_commit_leaves_zero_with_a_ttl_and_grants_nothing_extra(): void
    {
        $ledger = $this->ledger(['per_user_daily' => 1000]);
        $scopes = $ledger->scopesFor($this->ctx());
        $key = $scopes[0]->counterKey('2026-05-10');

        $reservation = $ledger->reserve($scopes, 500);
        $ledger->reset($scopes[0]);
        $ledger->commit($reservation, 100);

        self::assertSame(0, $ledger->used($scopes[0]));
        self::assertGreaterThan(0, self::privateValue($this->cache, 'storage')[$key]['expiresAt']);

        // Not -400: the next reservation gets exactly the limit, no more.
        $ledger->reserve($scopes, 1000);
        $this->expectException(BudgetRefused::class);
        $ledger->reserve($scopes, 1);
    }

    public function test_an_unidentified_user_has_no_budget_bucket(): void
    {
        $refused = 0;
        foreach ([null, [1, 2], ''] as $id) {
            $user = new GenericUser(['id' => $id]);

            self::assertFalse(UsageScope::identified($user));

            try {
                UsageScope::userHash($user);
                self::fail('a user without an identifier must not get a bucket');
            } catch (UserUnidentified) {
                $refused++;
            }
        }

        self::assertSame(3, $refused);
    }

    public function test_can_afford_and_reset(): void
    {
        $ledger = $this->ledger(['per_user_daily' => 1000, 'pricing' => ['input' => 1]]);
        $scopes = $ledger->scopesFor($this->ctx());

        $ledger->commit($ledger->reserve($scopes, 600), 600, 42);
        self::assertNull($ledger->canAfford($scopes, 400));
        self::assertSame('user', $ledger->canAfford($scopes, 401)->kind);
        self::assertSame(42, $this->cache->get($scopes[0]->costKey('2026-05-10')));

        self::assertSame(600, $ledger->reset($scopes[0]));
        self::assertSame(0, $ledger->used($scopes[0]));
        self::assertNull($this->cache->get($scopes[0]->costKey('2026-05-10')));
    }

    public function test_a_store_that_throws_is_a_store_failure_and_a_partial_reservation_is_undone(): void
    {
        $ledger = $this->ledger(['per_user_daily' => 1000, 'global_daily' => 1000]);
        $scopes = $ledger->scopesFor($this->ctx());

        // The user scope increments fine; the global one throws.
        $ledger->commit($ledger->reserve($scopes, 100), 100);

        // The user scope increments fine, then the global one throws: the user reservation is undone.
        $this->cache->failAfterIncrements = 1;
        try {
            $ledger->reserve($scopes, 100);
            self::fail('expected StoreFailure');
        } catch (StoreFailure) {
            self::addToAssertionCount(1);
        }
        $this->cache->failAfterIncrements = null;
        self::assertSame(100, $ledger->used($scopes[0]));
        self::assertSame(100, $ledger->used($scopes[1]));
    }

    private static function privateValue(object $object, string $property): mixed
    {
        $reflection = new \ReflectionProperty($object, $property);
        $reflection->setAccessible(true); // required before PHP 8.1

        return $reflection->getValue($object);
    }
}
