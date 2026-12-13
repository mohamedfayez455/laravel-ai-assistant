<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Authorization declared outside the action body: FormRequest::authorize(),
 * constructor / HasMiddleware middleware and authorizeResource().
 */
final class AuthorizationSourcesTest extends TestCase
{
    use DiscoversFixtures;

    private DiscoveryResult $result;

    protected function setUp(): void
    {
        parent::setUp();
        $this->result = $this->discoverFixtureOnce('AuthzShop', ['routes/web.php']);
    }

    // ---- FormRequest::authorize() ----

    /**
     * @return array<string, array{0: string}>
     */
    public static function strongAuthzRequests(): array
    {
        return [
            'user()->can' => ['can'],
            'Gate::allows' => ['gate'],
            'Gate::authorize (bare)' => ['gateAuthorize'],
            'if cannot() return false' => ['cannotGuard'],
            'hasPermissionTo' => ['permission'],
            'every OR disjunct is a check' => ['orAllChecks'],
            'if can() return true; return false' => ['allowGuard'],
            'abort_unless(can())' => ['abortUnless'],
        ];
    }

    /** @dataProvider strongAuthzRequests */
    #[DataProvider('strongAuthzRequests')]
    public function test_form_request_authorization_checks_are_strong(string $method): void
    {
        $op = $this->op('FormRequestController', $method);

        self::assertTrue($this->has($op, EvidenceCategory::Authorization, EvidenceStrength::StrongInference));
        self::assertTrue($op->completeness->authz);
        // Authorization is not ownership, and the IDOR wording ("no authorization found") must go.
        self::assertFalse($op->completeness->ownership);
        self::assertStringNotContainsString('no ownership scoping or authorization check', $this->statements($op, EvidenceCategory::Ownership));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function ownershipRequests(): array
    {
        return [
            '$user->id === route->user_id' => ['ownerEq'],
            'route->user()->is($user)' => ['ownerIs'],
            'route->user_id === auth()->id()' => ['ownerAuthId'],
            '$user->owns(route)' => ['owns'],
            'guard: !== then return false' => ['guardNotIdentical'],
            'authorize() inherited from an indexed parent' => ['inheriting'],
        ];
    }

    /** @dataProvider ownershipRequests */
    #[DataProvider('ownershipRequests')]
    public function test_form_request_ownership_comparisons_are_strong(string $method): void
    {
        $op = $this->op('FormRequestController', $method);

        self::assertTrue($this->has($op, EvidenceCategory::Ownership, EvidenceStrength::StrongInference));
        self::assertTrue($op->completeness->ownership);
        // The controller analyzer's stale "no ownership" unknown is dropped.
        self::assertSame([], array_filter($op->evidenceByCategory(EvidenceCategory::Ownership), static fn ($e) => $e->isUnknown()));
    }

    public function test_authorize_returning_true_is_not_authorization(): void
    {
        $op = $this->op('FormRequestController', 'alwaysTrue');

        self::assertFalse($this->has($op, EvidenceCategory::Authorization, EvidenceStrength::StrongInference));
        self::assertFalse($this->has($op, EvidenceCategory::Authorization, EvidenceStrength::VerifiedFact));
        self::assertStringContainsString('always returns true — no authorization', $this->statements($op, EvidenceCategory::Authorization));
        self::assertTrue($this->has($op, EvidenceCategory::Authorization, EvidenceStrength::WeakInference));
        self::assertFalse($op->eligibility->writeOk);
    }

    public function test_authorize_returning_false_is_a_weak_note(): void
    {
        $op = $this->op('FormRequestController', 'alwaysFalse');

        self::assertTrue($this->has($op, EvidenceCategory::Authorization, EvidenceStrength::WeakInference));
        self::assertFalse($this->has($op, EvidenceCategory::Authorization, EvidenceStrength::StrongInference));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notCreditedRequests(): array
    {
        return [
            'negated can()' => ['negatedCan'],
            'can() result unused' => ['unusedCheck'],
            'role check only' => ['role'],
            '!= comparison' => ['notEqual'],
            '!== comparison returned' => ['notIdentical'],
            'compared with request input' => ['inputCompare'],
            'no authorize() at all' => ['noAuthorize'],
            'can() || request input (OR bypass)' => ['orBypass'],
            'early return true before the check' => ['earlyReturn'],
            'check nested in an unrelated if' => ['nestedCheck'],
            'guard inside a loop' => ['loopGuard'],
            'allow-guard then non-false fallthrough' => ['allowGuardBypass'],
            'deny-guard with && request input' => ['andBypassGuard'],
            'loose == comparison' => ['looseEq'],
            'abort_if($user?->cannot()) (guest is null: nothing aborts)' => ['nullsafeDeny'],
            'nullsafe caller id compared with the route owner' => ['nullsafeOwner'],
            'caller id compared with a non-owner route attribute' => ['routeStatus'],
            '$user->owns(route->items) (not the route model)' => ['ownsItems'],
            'route->parent->isOwnedBy($user) (not the route model)' => ['ownedByParent'],
            'owner comparison on an unauthenticated route' => ['ownerEqGuest'],
        ];
    }

    /** @dataProvider notCreditedRequests */
    #[DataProvider('notCreditedRequests')]
    public function test_traps_are_not_credited(string $method): void
    {
        $op = $this->op('FormRequestController', $method);

        self::assertFalse($this->has($op, EvidenceCategory::Authorization, EvidenceStrength::StrongInference));
        self::assertFalse($this->has($op, EvidenceCategory::Authorization, EvidenceStrength::VerifiedFact));
        self::assertFalse($this->has($op, EvidenceCategory::Ownership, EvidenceStrength::StrongInference));
        self::assertFalse($op->completeness->ownership);
        self::assertFalse($op->eligibility->readOk);
        self::assertFalse($op->eligibility->writeOk);
    }

    public function test_missing_authorize_adds_no_authorization_evidence(): void
    {
        $op = $this->op('FormRequestController', 'noAuthorize');

        self::assertSame([], $op->evidenceByCategory(EvidenceCategory::Authorization));
    }

    // ---- Constructor middleware ----

    public function test_constructor_auth_counts_as_authentication_and_applies_per_action(): void
    {
        $show = $this->op('CtorController', 'show');
        self::assertTrue($this->has($show, EvidenceCategory::Authentication, EvidenceStrength::VerifiedFact));
        $citation = $show->evidenceByCategory(EvidenceCategory::Authentication)[0]->citations[0];
        self::assertSame('app/Http/Controllers/CtorController.php', $citation->file);
        self::assertNotNull($citation->lineStart);
    }

    public function test_constructor_can_middleware_only_applies_to_listed_action(): void
    {
        self::assertTrue($this->has($this->op('CtorController', 'update'), EvidenceCategory::Authorization, EvidenceStrength::VerifiedFact));
        self::assertSame([], $this->op('CtorController', 'show')->evidenceByCategory(EvidenceCategory::Authorization), 'can:... ->only([update]) must not cover show');
    }

    public function test_array_middleware_with_only_string_and_conditional_ctor_middleware(): void
    {
        $update = $this->op('ArrayMiddlewareController', 'update');
        self::assertTrue($this->has($update, EvidenceCategory::Authentication, EvidenceStrength::VerifiedFact));
        self::assertTrue($this->has($update, EvidenceCategory::Authorization, EvidenceStrength::VerifiedFact));

        // ->only('update') excludes show; the `if (...) { $this->middleware('auth') }` is not claimed.
        $show = $this->op('ArrayMiddlewareController', 'show');
        self::assertFalse($this->has($show, EvidenceCategory::Authentication, EvidenceStrength::VerifiedFact));
        self::assertTrue($this->has($show, EvidenceCategory::Authentication, EvidenceStrength::Unknown));
    }

    public function test_constructor_auth_prevents_a_false_auth_conflict_but_real_mismatch_remains(): void
    {
        self::assertFalse($this->op('CtorController', 'index')->hasConflict(), 'ctor auth covers the route without route-level auth');
        self::assertTrue($this->op('PlainController', 'index')->hasConflict(), 'no ctor auth: open vs protected is a real conflict');
    }

    public function test_legacy_middleware_options_array_only_and_except(): void
    {
        $index = $this->op('OptionsController', 'index');
        self::assertTrue($this->has($index, EvidenceCategory::Authentication, EvidenceStrength::VerifiedFact), "auth ['only' => ['index']]");
        self::assertSame([], $index->evidenceByCategory(EvidenceCategory::Authorization), "can: ['except' => ['index']]");
        self::assertFalse($index->hasConflict(), 'ctor auth covers index on both routes');

        $show = $this->op('OptionsController', 'show');
        self::assertStringNotContainsString('Controller OptionsController requires authentication', $this->statements($show, EvidenceCategory::Authentication), 'auth only applies to index; unreadable only-list is not claimed');
        self::assertTrue($this->has($show, EvidenceCategory::Authorization, EvidenceStrength::VerifiedFact));
        self::assertTrue($show->hasConflict(), 'show: one route has auth, the other does not, and ctor auth does not cover it');
    }

    public function test_parent_constructor_call_must_be_top_level(): void
    {
        self::assertFalse($this->has($this->op('NestedParentController', 'index'), EvidenceCategory::Authentication, EvidenceStrength::VerifiedFact));
    }

    // ---- authorizeResource ----

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function resourceActions(): array
    {
        return [
            'index' => ['index', true], 'show' => ['show', true], 'store' => ['store', true],
            'update' => ['update', true], 'destroy' => ['destroy', true],
            'export (outside the ability map)' => ['export', false],
        ];
    }

    /** @dataProvider resourceActions */
    #[DataProvider('resourceActions')]
    public function test_authorize_resource_follows_the_ability_map(string $action, bool $expected): void
    {
        $op = $this->op('ResourceController', $action);

        self::assertSame($expected, $this->has($op, EvidenceCategory::Authorization, EvidenceStrength::StrongInference));
    }

    public function test_authorize_resource_reports_the_policy_ability(): void
    {
        self::assertStringContainsString("'viewAny'", $this->statements($this->op('ResourceController', 'index'), EvidenceCategory::Authorization));
        self::assertStringContainsString("'delete'", $this->statements($this->op('ResourceController', 'destroy'), EvidenceCategory::Authorization));
    }

    public function test_authorize_resource_except_option(): void
    {
        self::assertSame([], $this->op('ResourceExceptController', 'index')->evidenceByCategory(EvidenceCategory::Authorization));
        self::assertTrue($this->has($this->op('ResourceExceptController', 'show'), EvidenceCategory::Authorization, EvidenceStrength::StrongInference));
    }

    // ---- HasMiddleware (Laravel 11+) ----

    public function test_has_middleware_only_except_and_positional_arguments(): void
    {
        $index = $this->op('HasMiddlewareController', 'index');
        self::assertTrue($this->has($index, EvidenceCategory::Authentication, EvidenceStrength::VerifiedFact), "'auth' string entry");
        self::assertSame([], $index->evidenceByCategory(EvidenceCategory::Authorization));

        $edit = $this->op('HasMiddlewareController', 'edit');
        self::assertStringContainsString('edit,order', $this->statements($edit, EvidenceCategory::Authorization));
        self::assertStringNotContainsString('view,order', $this->statements($edit, EvidenceCategory::Authorization));

        // positional: new Middleware('can:view,order', ['show'])
        $show = $this->op('HasMiddlewareController', 'show');
        self::assertStringContainsString('view,order', $this->statements($show, EvidenceCategory::Authorization));
        self::assertStringNotContainsString('edit,order', $this->statements($show, EvidenceCategory::Authorization));
    }

    // ---- Base controllers ----

    public function test_base_controller_constructor_middleware_is_inherited(): void
    {
        self::assertTrue($this->has($this->op('InheritedAuthController', 'index'), EvidenceCategory::Authentication, EvidenceStrength::VerifiedFact));
        self::assertTrue($this->has($this->op('ParentCalledController', 'index'), EvidenceCategory::Authentication, EvidenceStrength::VerifiedFact));
    }

    public function test_child_constructor_without_parent_call_drops_base_middleware(): void
    {
        self::assertFalse($this->has($this->op('OverriddenCtorController', 'index'), EvidenceCategory::Authentication, EvidenceStrength::VerifiedFact));
    }

    // ---- helpers ----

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

    private function statements(BusinessOperation $op, string $category): string
    {
        return implode(' | ', array_map(static fn ($e): string => $e->statement, $op->evidenceByCategory($category)));
    }
}
