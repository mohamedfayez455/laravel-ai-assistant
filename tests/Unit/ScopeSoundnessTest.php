<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Discovery\AdapterConfig;
use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Query-level ownership credit must be strict (the caller's id, a real user relation), unconditional, not widened,
 * and tied to the data the action returns/writes. Every trap here must stay uncredited.
 */
final class ScopeSoundnessTest extends TestCase
{
    use DiscoversFixtures;

    private const CONTROLLER = 'Fixtures\\ScopeShop\\Http\\Controllers\\ScopeController';

    /** @var array<string, DiscoveryResult> */
    private static array $results = [];

    private function discovered(string $key = 'default', array $settings = []): DiscoveryResult
    {
        return self::$results[$key] ??= $this->discoverFixture('ScopeShop', ['routes/web.php'], $settings === [] ? null : AdapterConfig::fromArray($settings));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function credited(): array
    {
        return [
            'where user_id = auth()->id() returned' => ['ownIndex'],
            'auth()->user()->orders() relation returned' => ['relIndex'],
            'scoped query held in a variable that is returned' => ['varIndex'],
            'scoped destructive query' => ['writeOwn'],
            'service callee returns the scoped query and the caller uses it' => ['serviceRows'],
        ];
    }

    /** @dataProvider credited */
    #[DataProvider('credited')]
    public function test_positives_stay_credited(string $method): void
    {
        self::assertTrue($this->strong($this->op($this->discovered(), $method)), $method);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notCredited(): array
    {
        return [
            // C1: loose value
            "where('user_id', \$request->input('user_id', auth()->id()))" => ['reqDefault'],
            "where('user_id', \$request->user_id ?: auth()->id())" => ['reqElvis'],
            "where('user_id', auth()->user()->manager_id)" => ['managerAttr'],
            "where('user_id', auth()->user()->company->owner_id)" => ['deepOwnerAttr'],
            // C2: arbitrary method on the user
            'auth()->user()->find($id)' => ['userFind'],
            'auth()->user()->newQuery()->where(id)' => ['userNewQuery'],
            'auth()->user()->getKey() then an unscoped find' => ['userGetKey'],
            'auth()->user()?->orders() (nullsafe)' => ['userNullsafe'],
            '$req->user()->orders() on a variable merely named like a request' => ['reqLikeVariable'],
            // C3: not flow-sensitive / not tied to the output
            'scope inside a branch, unscoped find otherwise' => ['conditionalScope'],
            'scoped count() then an unscoped find' => ['countThenFind'],
            'scoped exists() then an unscoped find' => ['existsThenFind'],
            'orWhere widens the scope' => ['orWhereWidened'],
            'withoutGlobalScopes() widens the scope' => ['withoutScopes'],
            'scoped query result discarded' => ['discardedQuery'],
            'scoped query variable never used' => ['scopedVariableUnused'],
            "whereBelongsTo(auth()->user(), 'manager')" => ['belongsToManager'],
            'service callee that only counts' => ['serviceCountOnly'],
            'service callee whose result is discarded' => ['serviceDiscarded'],
            'service call inside a branch' => ['serviceConditional'],
            'owner scope on an unauthenticated route (auth()->id() is null)' => ['guestOwn'],
            // C5: earlier loops / switch / try that can return
            'earlier foreach that can return' => ['afterForeachReturn'],
            'earlier switch that can return' => ['afterSwitchReturn'],
            'earlier try that can return' => ['afterTryReturn'],
            // depth (W8): checked with delegation_depth 3 below too
            'three-hop count-only callee (depth 1 config)' => ['depth3CountOnly'],
        ];
    }

    /** @dataProvider notCredited */
    #[DataProvider('notCredited')]
    public function test_traps_are_never_credited(string $method): void
    {
        $op = $this->op($this->discovered(), $method);

        self::assertFalse($this->strong($op), $method);
        self::assertFalse($op->eligibility->readOk, $method);
    }

    public function test_depth_three_credits_a_returning_chain_but_never_a_count_only_chain(): void
    {
        $two = $this->discovered('depth2', ['delegation_depth' => 2]);
        $three = $this->discovered('depth3', ['delegation_depth' => 3]);

        self::assertFalse($this->strong($this->op($two, 'depth3Rows')), 'only two hops are followed');
        self::assertTrue($this->strong($this->op($three, 'depth3Rows')));
        self::assertFalse($this->strong($this->op($three, 'depth3CountOnly')));
        self::assertFalse($this->strong($this->op($three, 'serviceCountOnly')));
    }

    public function test_a_configured_flat_column_enforces_its_companion(): void
    {
        $result = $this->discovered('flat', ['owner_columns' => ['user_id' => ['requires' => ['kind']]]]);

        self::assertFalse($this->strong($this->op($result, 'kindMissing')), 'companion missing');
        self::assertTrue($this->strong($this->op($result, 'kindPresent')));
    }

    private function op(DiscoveryResult $result, string $method): BusinessOperation
    {
        foreach ($result->operations as $op) {
            foreach ($op->entryPoints as $entry) {
                if ($entry->controllerMethod === $method && $entry->controllerClass === self::CONTROLLER) {
                    return $op;
                }
            }
        }

        self::fail("No operation for {$method}");
    }

    private function strong(BusinessOperation $op): bool
    {
        foreach ($op->evidenceByCategory(EvidenceCategory::Ownership) as $e) {
            if ($e->strength === EvidenceStrength::StrongInference || $e->strength === EvidenceStrength::VerifiedFact) {
                return true;
            }
        }

        return false;
    }
}
