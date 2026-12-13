<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ownership that is enforced outside the action body: policies (A), global scopes (B) and custom route
 * binding (C) — and the look-alikes that must NOT be credited.
 */
final class OwnershipSourcesTest extends TestCase
{
    use DiscoversFixtures;

    private DiscoveryResult $result;

    protected function setUp(): void
    {
        parent::setUp();
        $this->result = $this->discoverFixtureOnce('OwnershipShop', ['routes/web.php']);
    }

    // ---------------------------------------------------------------- positives

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function owned(): array
    {
        return [
            // A: policy invoked on a route-bound instance
            '$this->authorize' => ['PolicyController', 'show'],
            'Gate::authorize' => ['PolicyController', 'showViaGate'],
            'abort_unless(can())' => ['PolicyController', 'showViaCan'],
            'if cannot() abort' => ['PolicyController', 'showCannot'],
            'Model::findOrFail($routeId) then authorize' => ['PolicyController', 'showFind'],
            'route can:view,order middleware' => ['PolicyController', 'plain'],
            'controller can:view,order middleware' => ['CtorGuardController', 'show'],
            'authorizeResource show' => ['ResourceOrderController', 'show'],
            'policy: $user->id === $m->user_id' => ['AbilityController', 'view'],
            'policy: $m->user_id === $user->id && ...' => ['AbilityController', 'update'],
            'policy: $m->user()->is($user)' => ['AbilityController', 'delete'],
            'policy: $user->is($m->user)' => ['AbilityController', 'archive'],
            'policy: $m->user->is($user)' => ['AbilityController', 'restore'],
            'policy: $user->owns($m)' => ['AbilityController', 'own'],
            'policy: Response::allow()/deny() ternary' => ['AbilityController', 'ternary'],
            'policy: deny guard then return true' => ['AbilityController', 'guardStyle'],
            'policy: allow guard then return false' => ['AbilityController', 'ifAllow'],
            'policy: tenant_id equality' => ['AbilityController', 'tenant'],
            'policy: compares with auth()->id()' => ['AbilityController', 'authHelper'],
            'policy via #[UsePolicy]' => ['PolicyController', 'invoiceShow'],
            'policy via AuthServiceProvider $policies' => ['PolicyController', 'ticketShow'],
            'policy via Gate::policy()' => ['PolicyController', 'shipmentShow'],
            'policy before() only for admins' => ['PolicyController', 'memoShow'],
            // B: global scopes
            'closure global scope in booted()' => ['ScopeController', 'projectIndex'],
            'closure global scope + route-bound model' => ['ScopeController', 'projectShow'],
            '#[ScopedBy] scope class' => ['ScopeController', 'reportIndex'],
            'tenant trait bootBelongsToTenant()' => ['ScopeController', 'taskIndex'],
            'conditional scope on an authenticated route' => ['ScopeController', 'draftsAuth'],
            // C: custom route binding
            'resolveRouteBinding() on the model' => ['BindingController', 'contactShow'],
            'Route::bind() in a provider' => ['BindingController', 'quoteShow'],
            'Route::bind() in a route file' => ['BindingController', 'receiptShow'],
            'top-level Route::bind() in routes/extra/' => ['HardeningController', 'deepShow'],
            'policy: tenant attribute equality' => ['HardeningController', 'teamEq'],
            "before() only for hasRole('super-admin')" => ['HardeningController', 'vaultShow'],
        ];
    }

    /** @dataProvider owned */
    #[DataProvider('owned')]
    public function test_owned_reads_are_strong_and_read_eligible(string $controller, string $method): void
    {
        $op = $this->op($controller, $method);

        self::assertTrue($this->has($op, EvidenceCategory::Ownership, EvidenceStrength::StrongInference));
        self::assertTrue($op->completeness->ownership);
        self::assertSame([], array_filter($op->evidenceByCategory(EvidenceCategory::Ownership), static fn ($e) => $e->isUnknown()), 'the stale IDOR/no-ownership Unknown is reconciled away');
        self::assertFalse($op->hasConflict());
        self::assertTrue($op->eligibility->readOk, implode(' / ', $op->eligibility->readReasons));
    }

    public function test_policy_ownership_cites_the_policy_method_and_the_call_site(): void
    {
        $op = $this->op('PolicyController', 'show');
        $own = $this->strongOwnership($op);

        self::assertStringContainsString('OrderPolicy::view()', $own->statement);
        self::assertStringContainsString('$user->id === $order->user_id', $own->statement);

        $files = array_map(static fn ($c) => $c->file, $own->citations);
        self::assertContains('app/Policies/OrderPolicy.php', $files);
        self::assertContains('app/Http/Controllers/PolicyController.php', $files);

        $policy = $own->citations[0];
        self::assertSame('view', $policy->method);
        self::assertNotNull($policy->lineStart);

        // Authorization evidence is richer too: it points at the policy.
        $authz = array_filter($op->evidenceByCategory(EvidenceCategory::Authorization), static fn ($e) => str_contains($e->statement, 'Policy OrderPolicy::view()'));
        self::assertNotSame([], $authz);
    }

    public function test_write_with_policy_ownership_still_needs_tests(): void
    {
        $op = $this->op('PolicyController', 'updateOrder');

        self::assertTrue($this->has($op, EvidenceCategory::Ownership, EvidenceStrength::StrongInference));
        self::assertFalse($op->eligibility->writeOk);
        self::assertStringNotContainsString('ownership', implode(' ', $op->eligibility->writeReasons));
    }

    public function test_authorize_resource_credits_member_writes_but_never_makes_them_read_eligible(): void
    {
        foreach (['update', 'destroy'] as $action) {
            $op = $this->op('ResourceOrderController', $action);

            self::assertTrue($this->has($op, EvidenceCategory::Ownership, EvidenceStrength::StrongInference), $action);
            self::assertFalse($op->eligibility->readOk, $action);
        }
    }

    public function test_authorize_resource_only_covers_member_actions(): void
    {
        foreach (['index', 'store', 'export'] as $action) {
            self::assertFalse($this->has($this->op('ResourceOrderController', $action), EvidenceCategory::Ownership, EvidenceStrength::StrongInference), $action);
        }
    }

    public function test_tenant_scope_is_recorded_as_tenant_scoped(): void
    {
        self::assertStringContainsString('tenant-scoped', $this->strongOwnership($this->op('ScopeController', 'taskIndex'))->statement);
        self::assertStringContainsString('scoped to the authenticated user', $this->strongOwnership($this->op('ScopeController', 'projectIndex'))->statement);
    }

    public function test_admin_before_adds_a_weak_note_but_keeps_the_credit(): void
    {
        $op = $this->op('PolicyController', 'memoShow');

        self::assertStringContainsString('lets admins bypass ownership', $this->statements($op, EvidenceCategory::Ownership));
        self::assertTrue($this->has($op, EvidenceCategory::Ownership, EvidenceStrength::WeakInference));
    }

    // ---------------------------------------------------------------- traps

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function notOwned(): array
    {
        return [
            'policy returns true' => ['AbilityController', 'open'],
            'policy: ownership OR role' => ['AbilityController', 'orRole'],
            'policy compares with request input' => ['AbilityController', 'inputCompare'],
            'policy: role only' => ['AbilityController', 'roleOnly'],
            'policy: negated comparison allows' => ['AbilityController', 'negatedAllow'],
            'policy: owner true, else role' => ['AbilityController', 'elseRole'],
            'policy delegates to a helper' => ['AbilityController', 'viaHelper'],
            'policy only through Gate::define closure' => ['PolicyController', 'gadgetShow'],
            'policy ability returns true (document view)' => ['PolicyController', 'documentView'],
            'policy ownership || role (document update)' => ['PolicyController', 'documentUpdate'],
            'before() allows everyone' => ['PolicyController', 'noteShow'],
            'authorize(ability, Model::class)' => ['PolicyController', 'classString'],
            'authorize(viewAny, Model::class) + unscoped query' => ['PolicyController', 'index'],
            'model loaded from request input' => ['PolicyController', 'inputModel'],
            'authorize inside an if' => ['PolicyController', 'conditional'],
            'authorize after an early return' => ['PolicyController', 'afterEarlyReturn'],
            'bound variable reassigned' => ['PolicyController', 'reassigned'],
            'authorize after the write' => ['PolicyController', 'writeThenAuthorize'],
            'second model fetched from the URL, unscoped' => ['PolicyController', 'otherModel'],
            'can: middleware with a class name' => ['PolicyController', 'plainClassArg'],
            'can: middleware on another action' => ['CtorGuardController', 'other'],
            'nested {user}/{order} with scopeBindings()' => ['NestedController', 'show'],
            'nested route, only the child is authorized' => ['NestedController', 'showAuthorized'],
            'local scope never called by the action' => ['ScopeController', 'pageIndex'],
            'local scope called, but not global' => ['ScopeController', 'pageMine'],
            'bound model has no scope (scope is on another model)' => ['ScopeController', 'tagShow'],
            'one scoped, one unscoped model' => ['ScopeController', 'projectAndTag'],
            'scoped model + unscoped bound model' => ['ScopeController', 'labelAndTag'],
            'withoutGlobalScopes() in the action' => ['ScopeController', 'projectWithout'],
            'create-only on a scoped model' => ['ScopeController', 'projectStore'],
            'scope with orWhere' => ['ScopeController', 'ledgerIndex'],
            'scope with a negated where' => ['ScopeController', 'archiveIndex'],
            'global scope behind auth:guest,customer (guest guard)' => ['ScopeController', 'projectGuestGuard'],
            'conditional scope on a guest route' => ['ScopeController', 'draftsGuest'],
            'binding with an admin shortcut' => ['BindingController', 'voucherShow'],
            'Route::bind without ownership' => ['BindingController', 'wrongShow'],
            // hardening: before() that is not an explicit admin check (1)
            'before() allows role === customer' => ['HardeningController', 'couponShow'],
            "before() allows hasRole('user')" => ['HardeningController', 'badgeShow'],
            'before() allows any can() permission' => ['HardeningController', 'tokenShow'],
            // guests (3)
            'global scope on a guest route' => ['HardeningController', 'projectGuest'],
            'resolveRouteBinding on a guest route' => ['HardeningController', 'contactGuest'],
            'Route::bind on a guest route' => ['HardeningController', 'quoteGuest'],
            // chain must be rooted at the builder / returned (4)
            'scope queries another model, not the builder' => ['HardeningController', 'strayIndex'],
            'resolveRouteBinding owner query is not the returned one' => ['HardeningController', 'parcelShow'],
            'Route::bind owner query is not the returned one' => ['HardeningController', 'crateShow'],
            // auth()->user()->find() queries the users table (5)
            'Route::bind auth()->user()->findOrFail()' => ['HardeningController', 'hackShow'],
            'resolveRouteBinding auth()->user()->find()' => ['HardeningController', 'trickShow'],
            // column kind must match the value (6)
            'whereBelongsTo(user, approver)' => ['HardeningController', 'approvalIndex'],
            "where('user_id', auth()->user()->company_id)" => ['HardeningController', 'mismatchIndex'],
            "where('tenant_id', auth()->id())" => ['HardeningController', 'mismatch2Index'],
            // policy comparisons that are not ownership (7)
            'policy: $user->id === $order->tenant_id' => ['HardeningController', 'userVsTenant'],
            'policy: $user->id === $order->team_id' => ['HardeningController', 'userVsTeam'],
            'policy: $order->approver->is($user)' => ['HardeningController', 'approverRel'],
            'policy: $order->team->is($user)' => ['HardeningController', 'teamRel'],
            // aliases (8)
            'caller alias reassigned before can()' => ['HardeningController', 'aliasReassigned'],
            'scope alias reassigned' => ['HardeningController', 'aliasedIndex'],
            // raw ids / request identifiers consumed elsewhere (9)
            'DB::table() on the route id' => ['HardeningController', 'dbTable'],
            '$repo->find($routeId)' => ['HardeningController', 'repoFind'],
            'request input id passed to a service' => ['HardeningController', 'serviceOther'],
            'request->other_id passed to a service' => ['HardeningController', 'requestProp'],
            // scope opt-outs (10)
            'newModelQuery() in the action' => ['HardeningController', 'optOutNewQuery'],
            'model overrides newQuery()' => ['HardeningController', 'rebuiltIndex'],
            'boot() without parent::boot() skips trait scopes' => ['HardeningController', 'skipperIndex'],
            // other binders (11)
            'Route::model() replaces implicit binding' => ['HardeningController', 'thingShow'],
            '$router->bind() is never ownership' => ['HardeningController', 'routedShow'],
            'Route::bind nested in a group' => ['HardeningController', 'nestShow'],
            // 13: a 404 inside a payload is not a denial
            'early return with 404 only in the payload' => ['HardeningController', 'looseDeny'],
            // suggestions
            '$req is not the request' => ['HardeningController', 'viaReq'],
            'authorizeResource with a custom resourceAbilityMap()' => ['CustomResourceController', 'show'],
        ];
    }

    /** @dataProvider notOwned */
    #[DataProvider('notOwned')]
    public function test_look_alikes_are_not_credited(string $controller, string $method): void
    {
        $op = $this->op($controller, $method);

        self::assertFalse($this->has($op, EvidenceCategory::Ownership, EvidenceStrength::StrongInference));
        self::assertFalse($this->has($op, EvidenceCategory::Ownership, EvidenceStrength::VerifiedFact));
        self::assertFalse($op->completeness->ownership);
        self::assertFalse($op->eligibility->readOk);
        self::assertFalse($op->eligibility->writeOk);
    }

    public function test_idor_unknown_survives_when_nothing_is_credited(): void
    {
        $unknowns = array_filter($this->op('PolicyController', 'inputModel')->evidenceByCategory(EvidenceCategory::Ownership), static fn ($e) => $e->isUnknown());

        self::assertNotSame([], $unknowns);
    }

    public function test_open_policy_is_only_a_weak_authorization_note(): void
    {
        $op = $this->op('AbilityController', 'open');

        self::assertTrue($this->has($op, EvidenceCategory::Authorization, EvidenceStrength::WeakInference));
        self::assertStringContainsString('Policy OrderPolicy::open()', $this->statements($op, EvidenceCategory::Authorization));
    }

    public function test_before_allowing_everyone_neutralizes_the_authorization(): void
    {
        $op = $this->op('PolicyController', 'noteShow');

        self::assertTrue($op->hasConflict());
        self::assertStringContainsString('before() allows everyone', $this->statements($op, EvidenceCategory::Authorization));
    }

    public function test_before_on_a_non_admin_check_conflicts_instead_of_noting_a_bypass(): void
    {
        foreach (['couponShow', 'badgeShow', 'tokenShow'] as $method) {
            $op = $this->op('HardeningController', $method);

            self::assertTrue($op->hasConflict(), $method);
            self::assertStringContainsString('before() allows everyone', $this->statements($op, EvidenceCategory::Authorization), $method);
        }

        self::assertStringContainsString('lets admins bypass ownership', $this->statements($this->op('HardeningController', 'vaultShow'), EvidenceCategory::Ownership));
    }

    public function test_tenant_attribute_equality_is_labelled_tenant_scoped(): void
    {
        self::assertStringContainsString('tenant-scoped', $this->strongOwnership($this->op('HardeningController', 'teamEq'))->statement);
        self::assertStringContainsString('tenant-scoped', $this->strongOwnership($this->op('AbilityController', 'tenant'))->statement);
        self::assertStringNotContainsString('tenant-scoped', $this->strongOwnership($this->op('AbilityController', 'view'))->statement);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unreadableRegistrations(): array
    {
        return [
            'registration inside a loop' => ['OwnershipLoopRegistration'],
            'app(Gate::class)->before() outside a provider' => ['OwnershipAppGateBefore'],
            '$gate->before() with a role check' => ['OwnershipVarGateBefore'],
            'Gate::before() in bootstrap/app.php' => ['OwnershipBootstrapBefore'],
            'string-keyed Gate::policy() overriding the convention' => ['OwnershipStringPolicy'],
        ];
    }

    /** @dataProvider unreadableRegistrations */
    #[DataProvider('unreadableRegistrations')]
    public function test_registrations_we_cannot_trust_remove_the_credit(string $fixture): void
    {
        $result = $this->discoverFixture($fixture, ['routes/web.php']);
        $op = $result->operations[0];

        self::assertFalse($this->has($op, EvidenceCategory::Ownership, EvidenceStrength::StrongInference), $fixture);
        self::assertFalse($op->eligibility->readOk, $fixture);
    }

    public function test_gate_before_returning_true_neutralizes_every_policy(): void
    {
        $result = $this->discoverFixture('OwnershipGateBefore', ['routes/web.php']);
        $op = $this->operation($result, 'order-show') ?? $result->operations[0];

        self::assertFalse($this->has($op, EvidenceCategory::Ownership, EvidenceStrength::StrongInference));
        self::assertTrue($op->hasConflict());
        self::assertStringContainsString('Gate::before() allows everyone', $this->statements($op, EvidenceCategory::Authorization));
    }

    public function test_global_scope_opt_out_and_guest_scope_leave_a_note(): void
    {
        self::assertStringContainsString('withoutGlobalScope', $this->statements($this->op('ScopeController', 'projectWithout'), EvidenceCategory::Ownership));
        self::assertStringContainsString('not authenticated', $this->statements($this->op('ScopeController', 'draftsGuest'), EvidenceCategory::Ownership));
    }

    // ---------------------------------------------------------------- helpers

    private function op(string $controller, string $method): BusinessOperation
    {
        foreach ($this->result->operations as $op) {
            foreach ($op->entryPoints as $entry) {
                if ($entry->controllerMethod === $method && str_ends_with((string) $entry->controllerClass, '\\'.$controller)) {
                    return $op;
                }
            }
        }

        self::fail("No operation for {$controller}::{$method}");
    }

    private function has(BusinessOperation $op, string $category, string $strength): bool
    {
        foreach ($op->evidenceByCategory($category) as $e) {
            if ($e->strength === $strength) {
                return true;
            }
        }

        return false;
    }

    private function strongOwnership(BusinessOperation $op): Evidence
    {
        foreach ($op->evidenceByCategory(EvidenceCategory::Ownership) as $e) {
            if ($e->strength === EvidenceStrength::StrongInference) {
                return $e;
            }
        }

        self::fail('No strong ownership evidence');
    }

    private function statements(BusinessOperation $op, string $category): string
    {
        return implode(' | ', array_map(static fn ($e): string => $e->statement, $op->evidenceByCategory($category)));
    }
}
