<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\TestCase;

/**
 * The point of the tool is to never assert a security property that isn't there.
 * TrickyShop is a set of traps; the engine must claim NO ownership or
 * authorization for any of them.
 */
final class SafetyTest extends TestCase
{
    use DiscoversFixtures;

    private DiscoveryResult $result;

    protected function setUp(): void
    {
        parent::setUp();
        $this->result = $this->discoverFixture('TrickyShop', ['routes/web.php']);
    }

    public function test_negated_where_is_not_ownership(): void
    {
        $op = $this->byMethod('negatedWhere');
        self::assertFalse($op->completeness->ownership, 'where(!=) is the inverse of ownership');
        self::assertFalse($op->eligibility->readOk);
    }

    public function test_delete_on_auth_user_is_destructive_not_ownership(): void
    {
        $op = $this->byMethod('userDelete');
        self::assertSame(OperationKind::Destructive, $op->kind);
        self::assertFalse($op->completeness->ownership, 'delete() is not an ownership scope');
    }

    public function test_can_on_wrong_receiver_and_gatekeeper_are_not_authorization(): void
    {
        $op = $this->byMethod('fakeAuthz');
        self::assertSame([], $op->evidenceByCategory(EvidenceCategory::Authorization));
        self::assertFalse($op->completeness->ownership);
        self::assertFalse($op->eligibility->readOk);
    }

    public function test_collection_push_is_not_a_write(): void
    {
        $op = $this->byMethod('collectionPush');
        self::assertSame(OperationKind::Read, $op->kind);
        self::assertFalse($op->hasConflict(), 'push() must not trigger a GET-writes conflict');
        self::assertSame([], $op->evidenceByCategory(EvidenceCategory::SideEffect));
    }

    public function test_user_loaded_by_id_is_not_ownership(): void
    {
        $op = $this->byMethod('loadUserById');
        self::assertFalse($op->completeness->ownership, '$user->orders() where $user is loaded by id is a potential IDOR');
        self::assertFalse($op->eligibility->readOk);
    }

    public function test_policy_existence_is_not_authorization(): void
    {
        $op = $this->byMethod('policyButNoCall');
        self::assertSame(
            [],
            $op->evidenceByCategory(EvidenceCategory::Authorization),
            'a Policy class existing is not proof it is applied',
        );
    }

    private function byMethod(string $controllerMethod): BusinessOperation
    {
        foreach ($this->result->operations as $op) {
            foreach ($op->entryPoints as $entry) {
                if ($entry->controllerMethod === $controllerMethod) {
                    return $op;
                }
            }
        }

        self::fail("No operation found for TrickyController::{$controllerMethod}");
    }
}
