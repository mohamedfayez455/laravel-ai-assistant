<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Guardrails;

use Fixtures\GatewayShop\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use MohamedFayez\AiAssistant\Audit\Events\UsageReset;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Tests\GuardrailsTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `php artisan ai:usage` (ADR 0014 section 9): output, JSON, reset and the 0/1 exit codes.
 */
final class UsageCommandTest extends GuardrailsTestCase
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

    /**
     * @param  array<string, mixed>  $args
     * @return array{0: int, 1: string}
     */
    private function run_(array $args = []): array
    {
        $code = Artisan::call('ai:usage', $args + ['--no-interaction' => true]);

        return [$code, Artisan::output()];
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonOf(array $args): array
    {
        [$code, $out] = $this->run_($args + ['--json' => true]);
        self::assertSame(0, $code, $out);
        $data = json_decode($out, true);
        self::assertIsArray($data, $out);

        return $data;
    }

    private function tenants(): void
    {
        $this->app->bind(TenantResolver::class, fn (): TenantResolver => new class($this->alice->getAuthIdentifier()) implements TenantResolver
        {
            public function __construct(private $aliceId) {}

            public function resolve(AuthContext $ctx): ?string
            {
                return $ctx->user()->getAuthIdentifier() === $this->aliceId ? 'acme' : 'beta';
            }
        });
    }

    public function test_status_defaults_to_the_global_scope_and_prints_the_configuration(): void
    {
        $this->limits(['budgets.global_daily' => 5000]);
        $this->burn(1234);

        [$code, $out] = $this->run_();

        self::assertSame(0, $code);
        self::assertStringContainsString('user 200000', $out);
        self::assertStringContainsString('global 5000', $out);
        self::assertStringContainsString('UTC', $out);
        self::assertStringContainsString('1234', $out);
        self::assertStringContainsString('3766', $out);
        self::assertStringContainsString('2026-05-11T00:00:00+00:00', $out);
        self::assertStringContainsString('chats unlimited, tool calls 60', $out);
    }

    public function test_json_status_has_scopes_config_and_warnings(): void
    {
        $this->limits(['budgets.global_daily' => 5000, 'budgets.per_tenant_daily' => -4]);
        $this->burn(10);

        $data = $this->jsonOf([]);

        self::assertSame(['scopes', 'config', 'warnings'], array_keys($data));
        self::assertSame(['global'], array_keys($data['scopes']));
        self::assertSame(['scope', 'day', 'timezone', 'used', 'limit', 'remaining', 'exhausted', 'resets_at', 'estimated_cost', 'currency'], array_keys($data['scopes']['global']));
        self::assertSame(10, $data['scopes']['global']['used']);
        self::assertSame(200000, $data['config']['per_user_daily']);
        self::assertSame(0, $data['config']['per_tenant_daily']);
        self::assertNotSame([], $data['warnings']);
    }

    public function test_user_status_shows_the_user_their_tenant_and_the_global_scope(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000, 'budgets.per_tenant_daily' => 4000, 'budgets.global_daily' => 9000]);
        $this->tenants();
        $this->burn(100);
        $this->burn(222, $this->bob);

        $data = $this->jsonOf(['--user' => (string) $this->alice->id]);

        self::assertSame(['user', 'tenant', 'global'], array_keys($data['scopes']));
        self::assertSame(100, $data['scopes']['user']['used']);
        self::assertSame(100, $data['scopes']['tenant']['used']);
        self::assertSame(322, $data['scopes']['global']['used']);
    }

    public function test_user_can_be_found_with_an_explicit_model(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000]);
        $this->burn(77);

        $data = $this->jsonOf(['--user' => (string) $this->alice->id, '--model' => User::class]);

        self::assertSame(77, $data['scopes']['user']['used']);
    }

    public function test_tenant_status_shows_only_that_tenant(): void
    {
        $this->limits(['budgets.per_user_daily' => 10000, 'budgets.per_tenant_daily' => 40000]);
        $this->tenants();
        $this->burn(4242);
        $this->burn(777, $this->bob);

        [$code, $out] = $this->run_(['--tenant' => 'beta']);

        self::assertSame(0, $code);
        self::assertStringContainsString('777', $out);
        self::assertStringNotContainsString('4242', $out);
        self::assertSame(['tenant'], array_keys($this->jsonOf(['--tenant' => 'acme'])['scopes']));
    }

    public function test_failures_exit_with_one_and_never_leak_other_scopes(): void
    {
        $this->limits(['budgets.per_tenant_daily' => 4000, 'budgets.per_user_daily' => 10000]);
        $this->burn(4242);

        foreach ([
            ['action' => 'nope'],
            ['--user' => '999999'],
            ['--user' => (string) $this->alice->id, '--model' => 'Not\\A\\Class'],
            ['--user' => '1', '--tenant' => 'acme'],
            ['--tenant' => '../etc'],
        ] as $args) {
            [$code, $out] = $this->run_($args);
            self::assertSame(1, $code, json_encode($args).' '.$out);
            self::assertStringNotContainsString('4242', $out);
        }
    }

    public function test_an_unresolvable_tenant_is_a_generic_failure(): void
    {
        $this->limits(['budgets.per_tenant_daily' => 4000]);
        $this->app->bind(TenantResolver::class, fn (): TenantResolver => new class implements TenantResolver
        {
            public function resolve(AuthContext $ctx): ?string
            {
                throw new \RuntimeException('secret detail');
            }
        });

        [$code, $out] = $this->run_(['--user' => (string) $this->alice->id]);

        self::assertSame(1, $code);
        self::assertStringContainsString('tenant of this user could not be resolved', $out);
        self::assertStringNotContainsString('secret detail', $out);
    }

    public function test_an_unusable_store_exits_one_with_the_reason(): void
    {
        config(['cache.stores.nullish' => ['driver' => 'null'], 'ai-assistant.guardrails.store' => 'nullish']);

        [$code, $out] = $this->run_();

        self::assertSame(1, $code);
        self::assertStringContainsString('null cache store', $out);

        [$code, $out] = $this->run_(['--json' => true]);
        self::assertSame(1, $code);
        self::assertStringContainsString('"error"', $out);
    }

    public function test_reset_requires_exactly_one_target(): void
    {
        [$code, $out] = $this->run_(['action' => 'reset', '--yes' => true]);
        self::assertSame(1, $code);
        self::assertStringContainsString('Say what to reset', $out);

        [$code] = $this->run_(['action' => 'reset', '--global' => true, '--tenant' => 'acme', '--yes' => true]);
        self::assertSame(1, $code);
    }

    public function test_reset_without_yes_in_a_non_interactive_run_changes_nothing(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000]);
        $this->burn(300);

        [$code, $out] = $this->run_(['action' => 'reset', '--user' => (string) $this->alice->id]);

        self::assertSame(1, $code);
        self::assertStringContainsString('nothing was reset', $out);
        self::assertSame(300, $this->usedBy());
        self::assertSame([], $this->resets);
    }

    public function test_reset_with_yes_or_force_clears_the_scope_and_audits(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000]);
        $this->burn(300);

        [$code, $out] = $this->run_(['action' => 'reset', '--user' => (string) $this->alice->id, '--yes' => true]);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('now 0 tokens used', $out);
        self::assertSame(0, $this->usedBy());
        self::assertSame(['user'], array_column($this->resets, 'scope'));
        self::assertSame(['console'], array_column($this->resets, 'via'));
        self::assertSame([300], array_column($this->resets, 'previous_used'));

        $this->burn(50);
        [$code] = $this->run_(['action' => 'reset', '--user' => (string) $this->alice->id, '--force' => true]);
        self::assertSame(0, $code);
        self::assertSame(0, $this->usedBy());
    }

    public function test_reset_tenant_and_global_json(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000, 'budgets.per_tenant_daily' => 4000, 'budgets.global_daily' => 9000]);
        $this->tenants();
        $this->burn(100);
        $this->burn(40, $this->bob);

        $data = $this->jsonOf(['action' => 'reset', '--tenant' => 'acme', '--yes' => true]);
        self::assertSame(['reset' => true], array_intersect_key($data, ['reset' => 1]));
        self::assertSame('tenant', $data['scope']['scope']);
        self::assertSame(0, $data['scope']['used']);

        $this->jsonOf(['action' => 'reset', '--global' => true, '--yes' => true]);

        self::assertSame(['tenant', 'global'], array_column($this->resets, 'scope'));
        self::assertSame(100, $this->usedBy());
        self::assertSame(40, $this->usedBy($this->bob));
    }

    public function test_an_interactive_confirmation_is_honoured(): void
    {
        $this->limits(['budgets.per_user_daily' => 1000]);
        $this->burn(300);

        foreach ([['no', 1, 300], ['yes', 0, 0]] as [$answer, $exit, $left]) {
            $tester = new CommandTester(Artisan::all()['ai:usage']);
            $tester->setInputs([$answer]);

            self::assertSame($exit, $tester->execute(['action' => 'reset', '--user' => (string) $this->alice->id]));
            self::assertStringContainsString('Reset today\'s usage counter of user', $tester->getDisplay());
            self::assertSame($left, $this->usedBy());
        }
    }

    public function test_the_command_prints_estimated_cost_only_with_pricing(): void
    {
        [, $out] = $this->run_();
        self::assertStringNotContainsString('estimated cost', $out);

        $this->limits(['budgets.global_daily' => 100000, 'budgets.pricing' => ['currency' => 'USD', 'input' => 3.0]]);
        [, $out] = $this->run_();
        self::assertStringContainsString('estimated cost: 0.0000 USD', $out);
    }
}
