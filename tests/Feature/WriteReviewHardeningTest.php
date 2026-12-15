<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Review\ReviewActor;
use MohamedFayez\AiAssistant\Tests\WriteGatewayTestCase;

/**
 * P5 security review: a write sign-off never follows an override to another slug (move / accept), and publishing or
 * rolling back a write says how old the discovery evidence is and warns when it may be stale.
 */
final class WriteReviewHardeningTest extends WriteGatewayTestCase
{
    private const UPDATE = 'shop_write.update';

    private const CREATE = 'shop_write.create';

    /**
     * @return array<string, mixed>
     */
    private function overrideOf(string $slug): array
    {
        return json_decode((string) file_get_contents($this->overridesPath()), true)['overrides'][$slug] ?? [];
    }

    // ------------------------------------------------------------ LOW 5

    public function test_move_drops_the_write_sign_off_and_says_a_new_one_is_needed(): void
    {
        $this->allowWrites();
        $this->writeOverrides(['ghost.op' => $this->signoff(self::UPDATE) + ['reviewed_by' => 'jane']]);

        $code = $this->review('move', 'ghost.op', ['--to' => self::UPDATE]);
        $out = Artisan::output();

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('write sign-off was NOT moved', $out);
        self::assertStringContainsString('ai:review enable '.self::UPDATE, $out);
        self::assertArrayNotHasKey('write_signoff', $this->overrideOf(self::UPDATE));
        self::assertSame([], $this->overrideOf('ghost.op'));

        // Nothing is published from it.
        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::UPDATE, $this->toolsBySlug());
    }

    public function test_accept_refuses_a_sign_off_pinned_to_another_operation(): void
    {
        $this->allowWrites();
        // As if overrides.json was re-keyed by hand: UPDATE carries the sign-off and pin that were given to CREATE.
        $this->writeOverrides([self::UPDATE => $this->signoff(self::CREATE)]);
        $before = (string) file_get_contents($this->overridesPath());

        try {
            $this->manager()->accept(self::UPDATE, ReviewActor::cli());
            self::fail('accept must refuse');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString('given for another operation', $e->getMessage());
        }

        self::assertSame($before, (string) file_get_contents($this->overridesPath()));
    }

    public function test_accept_still_re_pins_a_sign_off_of_the_same_operation(): void
    {
        $this->allowWrites();
        $this->writeOverrides([self::UPDATE => $this->signoff(self::UPDATE)]);

        $ov = $this->manager()->accept(self::UPDATE, ReviewActor::cli());

        self::assertNotNull($ov->writeSignoff());
    }

    // ------------------------------------------------------------ LOW 6

    private function signedPublish(): void
    {
        $this->writeOverrides([self::UPDATE => $this->signoff(self::UPDATE)]);
        $this->allowWrites();
    }

    private function scanDir(int $mtime): string
    {
        $base = $this->dir.'/hostapp';
        @mkdir($base.'/app', 0755, true);
        file_put_contents($base.'/app/Thing.php', '<?php // x');
        touch($base.'/app/Thing.php', $mtime);
        config()->set('ai-assistant.discovery.base_path', $base);
        config()->set('ai-assistant.discovery.scan_paths', ['app']);

        return $base;
    }

    public function test_publishing_a_write_prints_the_report_age_and_sha256(): void
    {
        $this->signedPublish();
        $this->scanDir(time() - 86400 * 30);

        self::assertSame(0, $this->publish());
        $out = Artisan::output();

        self::assertStringContainsString('Write evidence: discovery report generated_at=', $out);
        self::assertStringContainsString('sha256='.hash_file('sha256', $this->reportPath()), $out);
        self::assertStringNotContainsString('Warning:', $out);
    }

    public function test_a_report_older_than_the_newest_php_file_warns(): void
    {
        $this->signedPublish();
        $this->scanDir(time() + 3600);

        self::assertSame(0, $this->publish());

        self::assertStringContainsString('older than the newest PHP file (Thing.php', Artisan::output());
    }

    public function test_a_report_older_than_the_configured_threshold_warns(): void
    {
        $this->signedPublish();
        $this->scanDir(time() - 86400 * 30);
        $report = json_decode((string) file_get_contents($this->reportPath()), true);
        $report['meta']['generated_at'] = gmdate('c', time() - 86400 * 10);
        file_put_contents($this->reportPath(), json_encode($report));

        self::assertSame(0, $this->publish());
        self::assertStringContainsString('older than the configured limit of 7 day(s)', Artisan::output());

        config()->set('ai-assistant.tools.write_report_max_age_hours', 0);
        self::assertSame(0, $this->publish());
        self::assertStringNotContainsString('Warning:', Artisan::output());
    }

    public function test_a_rollback_with_a_write_reports_the_evidence_age_too(): void
    {
        $this->signedPublish();
        $this->scanDir(time() + 3600);
        self::assertSame(0, $this->publish());

        $code = $this->review('rollback', '2', ['--yes' => true]);
        $out = Artisan::output();

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Write evidence: discovery report generated_at=', $out);
        self::assertStringContainsString('older than the newest PHP file', $out);
    }

    public function test_nothing_is_printed_when_no_write_is_published(): void
    {
        $this->scanDir(time() + 3600);

        self::assertSame(0, $this->publish());
        self::assertStringNotContainsString('Write evidence', Artisan::output());
        self::assertStringNotContainsString('Warning:', Artisan::output());
    }
}
