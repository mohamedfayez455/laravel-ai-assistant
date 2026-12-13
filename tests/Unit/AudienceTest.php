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
 * Who a route is really for: guest-accepting guards are not authentication, id-less
 * operations are not IDOR candidates, staff routes get staff wording, and merged
 * entry points with different auth are not described as "Authenticated".
 */
final class AudienceTest extends TestCase
{
    use DiscoversFixtures;

    private const IDOR = 'Possible IDOR';

    private DiscoveryResult $result;

    protected function setUp(): void
    {
        parent::setUp();
        $this->result = $this->discoverFixtureOnce('AudienceShop', ['routes/web.php']);
    }

    // ---- 1. guest-like guards ----

    /**
     * @return array<string, array{0: string}>
     */
    public static function guestRoutes(): array
    {
        return [
            'guest first' => ['guest-first/{order}'],
            'guest second' => ['guest-second/{order}'],
            'optional auth middleware' => ['optional/{order}'],
        ];
    }

    /** @dataProvider guestRoutes */
    #[DataProvider('guestRoutes')]
    public function test_guest_accepting_routes_are_not_authenticated(string $uri): void
    {
        $op = $this->opByUri($uri);

        self::assertFalse($this->has($op, EvidenceCategory::Authentication, EvidenceStrength::VerifiedFact));
        self::assertFalse($this->has($op, EvidenceCategory::Authentication, EvidenceStrength::StrongInference));
        self::assertTrue($this->has($op, EvidenceCategory::Authentication, EvidenceStrength::WeakInference));
        self::assertStringContainsString('callers may be unauthenticated', $this->statements($op, EvidenceCategory::Authentication));
        self::assertStringContainsString('No authentication middleware detected', $this->statements($op, EvidenceCategory::Authentication));
        self::assertStringNotContainsString(self::IDOR, $this->statements($op, EvidenceCategory::Ownership));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function authenticatedRoutes(): array
    {
        return [
            'single guard' => ['customer/{order}'],
            'guard list without guest' => ['multi/{order}'],
        ];
    }

    /** @dataProvider authenticatedRoutes */
    #[DataProvider('authenticatedRoutes')]
    public function test_real_guards_are_still_authenticated(string $uri): void
    {
        $op = $this->opByUri($uri);

        self::assertTrue($this->has($op, EvidenceCategory::Authentication, EvidenceStrength::VerifiedFact));
        self::assertFalse($this->has($op, EvidenceCategory::Authentication, EvidenceStrength::WeakInference));
        self::assertStringContainsString(self::IDOR, $this->statements($op, EvidenceCategory::Ownership));
    }

    // ---- 2. id-less operations ----

    /**
     * @return array<string, array{0: string}>
     */
    public static function idLessRoutes(): array
    {
        return [
            'GET /profile' => ['profile'],
            'POST /devices (non-id input)' => ['devices'],
            'DELETE /cart' => ['cart'],
        ];
    }

    /** @dataProvider idLessRoutes */
    #[DataProvider('idLessRoutes')]
    public function test_id_less_operations_are_not_flagged_as_idor(string $uri): void
    {
        $op = $this->opByUri($uri);

        self::assertStringNotContainsString(self::IDOR, $this->statements($op, EvidenceCategory::Ownership));
        self::assertStringContainsString('No object identifier in the request', $this->statements($op, EvidenceCategory::Ownership));
        self::assertTrue($this->has($op, EvidenceCategory::Ownership, EvidenceStrength::WeakInference));
        // No ownership credit: not eligible as a read.
        self::assertFalse($op->completeness->ownership);
        self::assertFalse($op->eligibility->readOk);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function identifierRoutes(): array
    {
        return [
            'route parameter' => ['orders/{order}'],
            'reads $request->order_id' => ['orders-by-input'],
            'reads request(order_id)' => ['orders-by-helper'],
            'request handed to a service' => ['orders-by-request'],
            'FormRequest with order_id' => ['orders-by-form'],
            'bulk input read' => ['orders-bulk'],
        ];
    }

    /** @dataProvider identifierRoutes */
    #[DataProvider('identifierRoutes')]
    public function test_operations_that_may_take_an_identifier_keep_the_idor_flag(string $uri): void
    {
        $op = $this->opByUri($uri);

        self::assertStringContainsString(self::IDOR, $this->statements($op, EvidenceCategory::Ownership));
        self::assertStringNotContainsString('No object identifier', $this->statements($op, EvidenceCategory::Ownership));
    }

    // ---- 3. staff routes ----

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function staffRoutes(): array
    {
        return [
            'auth:admin with route param' => ['admin/orders/{order}', 'auth:admin'],
            'role:admin' => ['admin/reports', 'role:admin'],
            'is_admin' => ['admin/stats', 'is_admin'],
        ];
    }

    /** @dataProvider staffRoutes */
    #[DataProvider('staffRoutes')]
    public function test_staff_routes_get_staff_wording(string $uri, string $marker): void
    {
        $op = $this->opByUri($uri);
        $text = $this->statements($op, EvidenceCategory::Ownership);

        self::assertStringContainsString("Staff/admin-guarded route (`{$marker}`): data is not scoped per caller", $text);
        self::assertStringNotContainsString(self::IDOR, $text);
        self::assertFalse($op->completeness->ownership);
        self::assertFalse($op->eligibility->readOk);
    }

    // ---- 4. merged entry points with different auth ----

    public function test_merged_entry_points_with_a_conflict_are_not_called_authenticated(): void
    {
        $op = $this->opByUri('merge/protected/{order}');

        self::assertCount(2, $op->entryPoints);
        self::assertTrue($this->has($op, EvidenceCategory::Authentication, EvidenceStrength::Conflict));

        $text = $this->statements($op, EvidenceCategory::Ownership);
        self::assertStringContainsString('Not consistently authenticated (see conflict)', $text);
        self::assertStringNotContainsString('Authenticated, but', $text);
    }

    private function opByUri(string $uri): BusinessOperation
    {
        foreach ($this->result->operations as $op) {
            foreach ($op->entryPoints as $entry) {
                if (ltrim((string) $entry->uri, '/') === $uri) {
                    return $op;
                }
            }
        }

        self::fail("No operation for {$uri}");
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
