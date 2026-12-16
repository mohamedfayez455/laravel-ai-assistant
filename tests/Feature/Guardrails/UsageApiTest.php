<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Guardrails;

use Illuminate\Support\Facades\Event;
use MohamedFayez\AiAssistant\Audit\Events\UsageReset;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\StoreFailure;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\TenantUnresolved;
use MohamedFayez\AiAssistant\Guardrails\UsageManager;
use MohamedFayez\AiAssistant\Guardrails\UsageScope;
use MohamedFayez\AiAssistant\Llm\LlmResponse;
use MohamedFayez\AiAssistant\Tests\GuardrailsTestCase;

/**
 * `AiAssistant::usage()`: UsageManager, UsageReport and ScopeUsage (ADR 0014 section 9).
 */
final class UsageApiTest extends GuardrailsTestCase
{
    /** @var list<array<string, mixed>> */
    private array $resets = [];

    protected function setUp(): void
    {
        parent::setUp();

        Event::listen(UsageReset::class, function (UsageReset $e): void {
            $this->resets[] = $e->record;
        });
    }

    private function tenantsAre(?string $alice): void
    {
        $this->app->bind(TenantResolver::class, fn (): TenantResolver => new class($alice, $this->alice->getAuthIdentifier()) implements TenantResolver
        {
            public function __construct(private ?string $tenant, private $aliceId) {}

            public function resolve(AuthContext $ctx): ?string
            {
                return $ctx->user()->getAuthIdentifier() === $this->aliceId ? $this->tenant : 'beta';
            }
        });
    }

    private function scope(string $kind, ?string $tenant = null): UsageScope
    {
        $scopes = $this->ledger()->scopesFor(GuardAuthContext::for($this->alice, null));

        foreach ($scopes as $scope) {
            if ($scope->kind === $kind) {
                return $scope;
            }
        }

        self::fail('No '.$kind.' scope.');
    }

    public function test_for_user_reports_the_user_scope_with_the_documented_shape(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000]);
        $this->burn(300);

        $report = AiAssistant::usage()->forUser($this->alice);

        self::assertNull($report->tenant);
        self::assertNull($report->global);
        self::assertSame(700, $report->effectiveRemaining);
        self::assertSame([
            'scope' => 'user', 'day' => '2026-05-10', 'timezone' => 'UTC', 'used' => 300, 'limit' => 1000, 'remaining' => 700,
            'exhausted' => false, 'resets_at' => '2026-05-11T00:00:00+00:00', 'estimated_cost' => null, 'currency' => null,
        ], $report->user->toArray());
        self::assertSame(['user', 'tenant', 'global', 'effective_remaining'], array_keys($report->toArray()));
    }

    public function test_the_current_user_is_the_default(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000]);
        $this->burn(100);
        $this->actingAs($this->alice);

        self::assertSame(100, AiAssistant::usage()->forUser()->user->used);
        self::assertSame(100, AiAssistant::usage()->forUser(GuardAuthContext::for($this->alice, null))->user->used);
        self::assertSame(0, AiAssistant::usage()->forUser($this->bob)->user->used);
    }

    public function test_a_chat_is_visible_in_the_usage_and_an_exhausted_scope_is_flagged(): void
    {
        $this->limits(['budgets.per_user_daily' => 5000]);
        $this->model([LlmResponse::text('ok', ['input_tokens' => 1000, 'output_tokens' => 200])]);
        $this->chat();

        $usage = AiAssistant::usage()->forUser($this->alice)->user;
        self::assertSame(1200, $usage->used);
        self::assertSame(3800, $usage->remaining);
        self::assertFalse($usage->exhausted);

        $this->burn(4000);
        self::assertTrue(AiAssistant::usage()->forUser($this->alice)->user->exhausted);
        self::assertSame(0, AiAssistant::usage()->forUser($this->alice)->effectiveRemaining);
    }

    public function test_tenant_and_global_scopes_are_part_of_the_report_and_the_effective_remaining_is_the_smallest(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000, 'budgets.per_tenant_daily' => 400, 'budgets.global_daily' => 5000]);
        $this->tenantsAre('acme');
        $this->burn(150);

        $report = AiAssistant::usage()->forUser($this->alice);

        self::assertSame(150, $report->user->used);
        self::assertSame(150, $report->tenant?->used);
        self::assertSame(150, $report->global?->used);
        self::assertSame(250, $report->effectiveRemaining);
        self::assertSame(400, AiAssistant::usage()->forTenant('acme')->limit);
        self::assertSame(150, AiAssistant::usage()->forTenant('acme')->used);
        self::assertSame(0, AiAssistant::usage()->forTenant('beta')->used);
        self::assertSame(150, AiAssistant::usage()->global()->used);
    }

    public function test_with_no_limits_the_effective_remaining_is_unbounded_and_the_cache_is_not_touched(): void
    {
        $this->limits(['budgets.per_user_daily' => 0, 'guardrails.tool_calls_per_minute' => 0]);
        config(['cache.default' => 'null']);

        $report = AiAssistant::usage()->forUser($this->alice);

        self::assertSame(PHP_INT_MAX, $report->effectiveRemaining);
        self::assertNull($report->user->remaining);
        self::assertSame(0, $report->user->limit);
        self::assertSame(0, AiAssistant::usage()->global()->used);
    }

    public function test_an_unusable_store_throws_store_failure(): void
    {
        config(['cache.stores.nullish' => ['driver' => 'null'], 'ai-assistant.guardrails.store' => 'nullish']);

        $this->expectException(StoreFailure::class);

        AiAssistant::usage()->forUser($this->alice);
    }

    public function test_an_unresolvable_tenant_throws_when_tenant_budgets_are_on(): void
    {
        $this->limits(['budgets.per_tenant_daily' => 100]);
        $this->app->bind(TenantResolver::class, fn (): TenantResolver => new class implements TenantResolver
        {
            public function resolve(AuthContext $ctx): ?string
            {
                throw new \RuntimeException('boom');
            }
        });

        $this->expectException(TenantUnresolved::class);

        AiAssistant::usage()->forUser($this->alice);
    }

    public function test_an_invalid_tenant_key_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        AiAssistant::usage()->forTenant('../etc');
    }

    public function test_reset_user_clears_only_that_user_returns_the_new_state_and_audits(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000]);
        $this->burn(300);
        $this->burn(200, $this->bob);

        $after = AiAssistant::usage()->resetUser($this->alice);

        self::assertSame(0, $after->used);
        self::assertSame(1000, $after->remaining);
        self::assertSame(0, $this->usedBy($this->alice));
        self::assertSame(200, $this->usedBy($this->bob));
        self::assertCount(1, $this->resets);
        self::assertSame(['scope' => 'user', 'subject' => (string) $this->alice->getAuthIdentifier(), 'day' => '2026-05-10', 'previous_used' => 300, 'via' => 'php'], $this->resets[0]);
    }

    public function test_reset_tenant_and_global(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000, 'budgets.per_tenant_daily' => 400, 'budgets.global_daily' => 5000]);
        $this->tenantsAre('acme');
        $this->burn(150);

        self::assertSame(0, AiAssistant::usage()->resetTenant('acme')->used);
        $report = AiAssistant::usage()->forUser($this->alice);
        self::assertSame(150, $report->user->used);
        self::assertSame(0, $report->tenant?->used);
        self::assertSame(150, $report->global?->used);

        self::assertSame(0, AiAssistant::usage()->resetGlobal()->used);
        self::assertSame(150, AiAssistant::usage()->forUser($this->alice)->user->used);

        self::assertSame(['tenant', 'global'], array_column($this->resets, 'scope'));
        self::assertSame([150, 150], array_column($this->resets, 'previous_used'));
        self::assertSame(['acme', null], array_column($this->resets, 'subject'));
    }

    public function test_usage_is_a_fresh_instance_per_call(): void
    {
        self::assertInstanceOf(UsageManager::class, AiAssistant::usage());
        self::assertNotSame(AiAssistant::usage(), AiAssistant::usage());
    }

    public function test_estimated_cost_appears_only_with_pricing(): void
    {
        $this->limits(['budgets.per_user_daily' => 100000, 'budgets.pricing' => ['currency' => 'EUR', 'input' => 3.0, 'output' => 15.0]]);
        // Charge directly: the cost counter is what a priced chat would have committed.
        $scope = $this->scope('user');
        $this->ledger()->commit($this->ledger()->reserve([$scope], 1), 4000, 4500000);

        $usage = AiAssistant::usage()->forUser($this->alice)->user;

        self::assertSame(4.5, $usage->estimatedCost);
        self::assertSame('EUR', $usage->currency);
        self::assertSame(0.0, AiAssistant::usage()->global()->estimatedCost);
    }
}
