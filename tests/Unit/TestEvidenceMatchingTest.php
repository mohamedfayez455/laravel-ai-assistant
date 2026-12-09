<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\TestCase;

/**
 * Test evidence is parsed from the AST: route names, URI+verb and controller
 * actions are strong; a class reference alone is weak; look-alikes are nothing.
 */
final class TestEvidenceMatchingTest extends TestCase
{
    use DiscoversFixtures;

    private function strength(string $slug): string
    {
        $result = $this->discoverFixture('TestMatching', ['routes/web.php']);
        $op = $this->operation($result, $slug);
        self::assertNotNull($op, "operation {$slug} missing; got ".implode(',', array_map(static fn ($o) => $o->slug, $result->operations)));

        $evidence = $op->evidenceByCategory(EvidenceCategory::Test);
        self::assertCount(1, $evidence);

        return $evidence[0]->strength;
    }

    public function test_route_name_call_is_strong_with_citation(): void
    {
        $result = $this->discoverFixture('TestMatching', ['routes/web.php']);
        $op = $this->operation($result, 'order.create');
        $evidence = $op->evidenceByCategory(EvidenceCategory::Test)[0];

        self::assertSame(EvidenceStrength::StrongInference, $evidence->strength);
        self::assertSame('tests/Feature/OrderTest.php', $evidence->citations[0]->file);
        self::assertSame('test_store_by_route_name', $evidence->citations[0]->method);
        self::assertSame(14, $evidence->citations[0]->lineStart);
    }

    public function test_verb_and_uri_with_dynamic_id_is_strong(): void
    {
        self::assertSame(EvidenceStrength::StrongInference, $this->strength('order.cancel'));
    }

    public function test_controller_action_pair_is_strong(): void
    {
        self::assertSame(EvidenceStrength::StrongInference, $this->strength('report.export'));
    }

    public function test_wrong_verb_on_same_uri_is_not_strong(): void
    {
        // Only a class reference remains, so it is weak, never strong.
        self::assertSame(EvidenceStrength::WeakInference, $this->strength('invoice.update'));
    }

    public function test_lookalike_test_class_name_does_not_match_controller(): void
    {
        self::assertSame(EvidenceStrength::Unknown, $this->strength('user.list'));
    }

    public function test_comment_or_string_mentioning_route_name_does_not_match(): void
    {
        self::assertSame(EvidenceStrength::Unknown, $this->strength('home.list'));
    }

    public function test_write_eligibility_requires_strong_test_evidence(): void
    {
        $result = $this->discoverFixture('TestMatching', ['routes/web.php']);
        $op = $this->operation($result, 'invoice.update');

        self::assertTrue($op->completeness->tests, 'weak evidence still fills the slot');
        self::assertFalse($op->eligibility->writeOk);
        self::assertStringContainsString('weak', implode(' ', $op->eligibility->writeReasons));
    }

    /**
     * @return array<string, string> slug => test-evidence strength for TestMatchingHttp
     */
    private function httpStrengths(): array
    {
        $result = $this->discoverFixture('TestMatchingHttp', ['routes/web.php']);
        $out = [];

        foreach ($result->operations as $op) {
            $out[$op->slug] = $op->evidenceByCategory(EvidenceCategory::Test)[0]->strength;
        }

        return $out;
    }

    public function test_most_specific_route_gets_the_credit(): void
    {
        $s = $this->httpStrengths();

        self::assertSame(EvidenceStrength::StrongInference, $s['page.update_me']);
        self::assertSame(EvidenceStrength::Unknown, $s['page.update_user'], 'PUT /users/me must not credit users/{user}');
        self::assertSame(EvidenceStrength::StrongInference, $s['page.export_all']);
        self::assertSame(EvidenceStrength::Unknown, $s['page.show_order'], 'GET /orders/export must not credit orders/{order}');
    }

    public function test_route_name_with_parameters_is_strong(): void
    {
        self::assertSame(EvidenceStrength::StrongInference, $this->httpStrengths()['page.show_widget']);
    }

    public function test_non_http_get_calls_are_not_counted(): void
    {
        self::assertSame(EvidenceStrength::Unknown, $this->httpStrengths()['page.cached_key']);
    }

    public function test_pest_bare_helpers_and_this_in_closures(): void
    {
        $s = $this->httpStrengths();

        self::assertSame(EvidenceStrength::StrongInference, $s['page.pest_get'], 'bare get()');
        self::assertSame(EvidenceStrength::StrongInference, $s['page.pest_post'], 'actingAs()->post()');
        self::assertSame(EvidenceStrength::StrongInference, $s['page.root'], "\$this->get('/') in it() closure");
    }

    public function test_absolute_config_and_interpolated_base_urls(): void
    {
        $s = $this->httpStrengths();

        self::assertSame(EvidenceStrength::StrongInference, $s['page.absolute']);
        self::assertSame(EvidenceStrength::StrongInference, $s['page.config']);
        self::assertSame(EvidenceStrength::StrongInference, $s['page.interpolated']);
    }

    public function test_clean_shop_write_operations_have_strong_test_evidence(): void
    {
        $result = $this->discoverFixture('CleanShop', ['routes/api.php', 'routes/web.php']);

        foreach (['order.create', 'order.cancel'] as $slug) {
            $evidence = $this->operation($result, $slug)->evidenceByCategory(EvidenceCategory::Test);
            self::assertSame(EvidenceStrength::StrongInference, $evidence[0]->strength, $slug);
        }
    }
}
