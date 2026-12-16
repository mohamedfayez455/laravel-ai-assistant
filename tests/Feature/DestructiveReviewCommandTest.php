<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Console\ReviewCommand;
use MohamedFayez\AiAssistant\Review\EvidenceDigest;
use MohamedFayez\AiAssistant\Review\ReviewManager;
use MohamedFayez\AiAssistant\Tests\DestructiveGatewayTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `ai:review` flows for destructive operations (ADR 0015 §2.C): enable --destructive --reason with a typed slug,
 * display, list --status=destructive, disable, accept, reset, move.
 */
final class DestructiveReviewCommandTest extends DestructiveGatewayTestCase
{
    private const ADDRESS = 'shop_destructive.destroy_address';

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: int, 1: string}
     */
    private function run2(string $action, ?string $target = null, array $options = []): array
    {
        $code = $this->review($action, $target, $options);

        return [$code, Artisan::output()];
    }

    private function overridesBytes(): ?string
    {
        return is_file($this->overridesPath()) ? (string) file_get_contents($this->overridesPath()) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function overrideOf(string $slug): array
    {
        return json_decode((string) file_get_contents($this->overridesPath()), true)['overrides'][$slug];
    }

    /**
     * @return array<string, mixed>
     */
    private function yes(): array
    {
        return ['--destructive' => true, '--reason' => self::REASON, '--yes' => true, '--by' => 'jane'];
    }

    // ------------------------------------------------------------- enable

    public function test_enable_signs_a_destructive_operation_off_pins_the_route_and_the_digest_and_publishes_it(): void
    {
        $this->allowDestructive();
        [$code, $out] = $this->run2('enable', self::ADDRESS, $this->yes());

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Saved.', $out);
        self::assertStringContainsString('would run: DELETE shop/addresses/{address} (path parameters only)', $out);
        self::assertStringContainsString('model: Fixtures\\GatewayShop\\Models\\Address (action parameter $address)', $out);
        self::assertStringContainsString('soft-delete chain: Fixtures\\GatewayShop\\Models\\Address -> Fixtures\\GatewayShop\\Models\\Concerns\\Archivable -> Illuminate\\Database\\Eloquent\\SoftDeletes', $out);
        self::assertStringContainsString('tests: satisfied by discovered evidence', $out);
        self::assertStringContainsString('admin ability: ai-assistant.destructive (NOT defined)', $out);

        $ov = $this->overrideOf(self::ADDRESS);
        self::assertSame(self::REASON, $ov['destructive_signoff']['reason']);
        self::assertSame($this->signoff(self::ADDRESS)['destructive_signoff']['evidence_digest'], $ov['destructive_signoff']['evidence_digest']);
        self::assertSame('Fixtures\\GatewayShop\\Models\\Address', $ov['destructive_signoff']['model']);
        self::assertSame($this->signoff(self::ADDRESS)['fingerprint'], $ov['fingerprint']);
        self::assertSame('jane', $ov['reviewed_by']);
        self::assertArrayNotHasKey('enabled', $ov);
        self::assertArrayNotHasKey('write_signoff', $ov);

        self::assertSame(0, $this->publish());
        self::assertSame('destructive', $this->toolsBySlug()[self::ADDRESS]['kind']);
        $published = Artisan::output();
        self::assertStringContainsString('[DESTRUCTIVE, admin + password]', $published);
        self::assertStringContainsString('ai-assistant.destructive', $published);
    }

    public function test_a_defined_ability_is_shown_as_defined_and_silences_the_warning(): void
    {
        $this->allowDestructive();
        $this->app['Illuminate\\Contracts\\Auth\\Access\\Gate']->define('ai-assistant.destructive', static fn ($user = null): bool => true);

        [$code, $out] = $this->run2('enable', self::ADDRESS, $this->yes());

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('admin ability: ai-assistant.destructive (defined)', $out);
    }

    /**
     * Run ai:review with scripted answers to its prompts (what a developer types).
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $answers
     * @return array{0: int, 1: string}
     */
    private function typed(array $input, array $answers): array
    {
        $command = $this->app->make(ReviewCommand::class);
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);
        $tester->setInputs($answers);
        $code = $tester->execute($input, ['interactive' => true]);

        return [$code, $tester->getDisplay()];
    }

    public function test_the_typed_slug_is_required_without_yes(): void
    {
        $this->allowDestructive();
        $input = ['action' => 'enable', 'target' => self::ADDRESS, '--destructive' => true, '--reason' => self::REASON];

        // Nobody to answer (a script or CI): a failure exit code with a clear message (no Symfony exception), nothing written.
        self::assertSame(1, $this->review('enable', self::ADDRESS, ['--destructive' => true, '--reason' => self::REASON, '--no-interaction' => true]));
        $out = Artisan::output();
        self::assertStringContainsString('no terminal to answer on', $out);
        self::assertStringContainsString('--yes together with --destructive', $out);
        self::assertNull($this->overridesBytes());

        // A wrong slug, a confirmation word or an empty answer do not sign it off.
        foreach (['wrong.slug', 'yes', ''] as $answer) {
            [$code, $out] = $this->typed($input, [$answer]);

            self::assertSame(1, $code, $answer);
            self::assertStringContainsString('Aborted.', $out);
            self::assertNull($this->overridesBytes(), $answer);
        }

        [$code, $out] = $this->typed($input, [self::ADDRESS]);
        self::assertSame(0, $code, $out);
        self::assertSame(self::REASON, $this->overrideOf(self::ADDRESS)['destructive_signoff']['reason']);
    }

    public function test_yes_alone_does_not_sign_off_a_destructive_operation(): void
    {
        $this->allowDestructive();

        [$code, $out] = $this->run2('enable', self::ADDRESS, ['--yes' => true, '--reason' => self::REASON]);
        self::assertSame(1, $code);
        self::assertStringContainsString('destructive operations need --destructive and --reason', $out);

        [$code, $out] = $this->run2('enable', self::ADDRESS, ['--yes' => true, '--destructive' => true]);
        self::assertSame(1, $code);
        self::assertStringContainsString('destructive operations need --destructive and --reason', $out);

        self::assertNull($this->overridesBytes());
    }

    public function test_a_short_reason_is_refused(): void
    {
        $this->allowDestructive();
        [$code, $out] = $this->run2('enable', self::ADDRESS, ['--destructive' => true, '--yes' => true, '--reason' => 'too short']);

        self::assertSame(1, $code);
        self::assertStringContainsString('20-500 characters', $out);
        self::assertNull($this->overridesBytes());
    }

    public function test_destructive_flag_on_a_read_or_write_is_refused(): void
    {
        $this->allowDestructive();

        foreach (['order.list', 'shop_destructive.restore_address'] as $slug) {
            [$code, $out] = $this->run2('enable', $slug, $this->yes());

            self::assertSame(1, $code, $slug);
            self::assertStringContainsString('--destructive only applies to kind=destructive', $out, $slug);
        }

        self::assertNull($this->overridesBytes());
    }

    public function test_every_switch_audit_and_key_is_required_and_the_overrides_file_stays_untouched(): void
    {
        $cases = [
            'writes off' => [static function (): void {
                config()->set('ai-assistant.tools.allow_writes', false);
            }, 'tools.allow_writes is false'],
            'destructive off' => [static function (): void {
                config()->set('ai-assistant.tools.allow_destructive', false);
            }, 'tools.allow_destructive is false'],
            'audit off' => [static function (): void {
                config()->set('ai-assistant.audit.enabled', false);
            }, 'destructive tools require audit.enabled'],
            'no key' => [static function (): void {
                config()->set('app.key', '');
            }, 'app.key is empty'],
        ];

        foreach ($cases as $label => [$change, $message]) {
            $this->allowDestructive();
            $change();
            // The manager is a singleton per container: rebuild it so it reads the changed config.
            $this->app->forgetInstance(ReviewManager::class);

            [$code, $out] = $this->run2('enable', self::ADDRESS, $this->yes());

            self::assertSame(1, $code, $label.': '.$out);
            self::assertStringContainsString($message, $out, $label);
            self::assertNull($this->overridesBytes(), $label);
        }
    }

    public function test_hard_bulk_unknown_and_contradicted_operations_cannot_be_signed_off(): void
    {
        $this->allowDestructive();
        $this->editOp('shop_destructive.destroy_note', static function (array $op): array {
            $op['soft_delete']['contradicted_by'] = ['tests/Feature/NoteTest.php:9'];

            return $op;
        });

        $refused = [
            'shop_destructive.destroy_addresses' => 'No strong',
            'shop_destructive.destroy_many_addresses' => 'No strong',
            'shop_destructive.destroy_each' => 'No strong',
            'shop_destructive.destroy_both' => 'No strong',
            'shop_destructive.purge_address' => 'not a provable soft delete (hard)',
            'shop_destructive.truncate_addresses' => 'No strong',
            'shop_destructive.destroy_coupon' => 'not a provable soft delete (hard)',
            'shop_destructive.destroy_attachment' => 'not a provable soft delete (hard)',
            'shop_destructive.archive_via_service' => 'not a provable soft delete (unknown)',
            'shop_destructive.destroy_invoice' => 'not a provable soft delete (unknown)',
            'shop_destructive.destroy_quietly' => 'not a provable soft delete (unknown)',
            'shop_destructive.destroy_or_fail' => 'not a provable soft delete (unknown)',
            'shop_destructive.destroy_note' => 'runtime traces observed a SQL DELETE',
            'order.delete' => 'not a provable soft delete (hard)',
        ];

        foreach ($refused as $slug => $message) {
            [$code, $out] = $this->run2('enable', $slug, $this->yes());

            self::assertSame(1, $code, $slug.': '.$out);
            self::assertStringContainsString($message, $out, $slug);
            self::assertNull($this->overridesBytes(), $slug);
        }
    }

    public function test_the_runtime_probe_refuses_a_sign_off(): void
    {
        $this->allowDestructive();
        [$code, $out] = $this->run2('enable', 'shop_destructive.destroy_shredder', $this->yes());

        self::assertSame(1, $code);
        self::assertStringContainsString('soft-delete probe: Fixtures\\GatewayShop\\Models\\Shredder::delete() is overridden', $out);
        self::assertNull($this->overridesBytes());
    }

    public function test_a_post_archive_route_cannot_be_signed_off(): void
    {
        $this->allowDestructive();

        foreach (['shop_destructive.archive_address', 'shop_destructive.destroy_mixed_note'] as $slug) {
            [$code, $out] = $this->run2('enable', $slug, $this->yes());

            self::assertSame(1, $code, $slug);
            self::assertStringContainsString('destructive route must be DELETE only', $out, $slug);
        }

        self::assertNull($this->overridesBytes());
    }

    // ------------------------------------------------------------- display

    public function test_list_status_destructive_shows_the_state_and_verdict(): void
    {
        $this->allowDestructive();
        [$code, $out] = $this->run2('list', null, ['--status' => 'destructive']);

        self::assertSame(0, $code, $out);
        self::assertMatchesRegularExpression('/'.preg_quote(self::ADDRESS, '/').'\s*\|\s*candidate\s*\|\s*soft/', $out);
        self::assertMatchesRegularExpression('/shop_destructive\.purge_address\s*\|\s*ineligible\s*\|\s*hard/', $out);
        self::assertStringNotContainsString('order.list', $out);

        $this->run2('enable', self::ADDRESS, $this->yes());
        [, $out] = $this->run2('list', null, ['--status' => 'destructive']);
        self::assertMatchesRegularExpression('/'.preg_quote(self::ADDRESS, '/').'\s*\|\s*signed_off\s*\|\s*soft/', $out);
    }

    public function test_show_prints_the_destructive_block_and_the_reason(): void
    {
        $this->allowDestructive();
        $this->run2('enable', self::ADDRESS, $this->yes());
        [$code, $out] = $this->run2('show', self::ADDRESS);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('destructive', $out);
        self::assertStringContainsString(self::REASON, $out);
    }

    // ------------------------------------------------------------- lifecycle

    public function test_disable_revokes_the_sign_off_and_the_tool(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        self::assertArrayHasKey(self::ADDRESS, $this->toolsBySlug());

        self::assertSame(0, $this->review('disable', self::ADDRESS));
        self::assertSame(0, $this->publish());

        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
        self::assertArrayNotHasKey(self::ADDRESS, json_decode((string) file_get_contents($this->overridesPath()), true)['overrides']);
    }

    public function test_reset_removes_the_override_and_the_tool(): void
    {
        $this->publishSignedOff(self::ADDRESS);

        self::assertSame(0, $this->review('reset', self::ADDRESS, ['--yes' => true]));
        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
    }

    public function test_a_changed_soft_delete_proof_makes_the_sign_off_stale_and_accept_re_pins_it(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        $this->editOp(self::ADDRESS, static function (array $op): array {
            $op['soft_delete']['binding_notes'][] = 'the route binds address by field "uuid"';

            return $op;
        });

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
        self::assertSame('stale', $this->findingsNow()[self::ADDRESS]['status']);

        [$code, $out] = $this->run2('accept', self::ADDRESS, ['--yes' => true]);
        self::assertSame(0, $code, $out);
        self::assertSame(0, $this->publish());
        self::assertArrayHasKey(self::ADDRESS, $this->toolsBySlug());
        self::assertSame((new EvidenceDigest)->ofDestructive($this->op(self::ADDRESS)), $this->overrideOf(self::ADDRESS)['destructive_signoff']['evidence_digest']);
    }

    public function test_accept_refuses_when_the_proof_no_longer_holds(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        $this->editOp(self::ADDRESS, static function (array $op): array {
            $op['soft_delete']['verdict'] = 'bulk';

            return $op;
        });
        $before = $this->overridesBytes();

        [$code, $out] = $this->run2('accept', self::ADDRESS, ['--yes' => true]);

        self::assertSame(1, $code);
        self::assertStringContainsString('destructive gate', $out);
        self::assertSame($before, $this->overridesBytes());
    }

    public function test_move_drops_the_destructive_sign_off(): void
    {
        $this->publishSignedOff(self::ADDRESS);

        // The operation was renamed by a re-discovery: the old slug is orphaned.
        $this->editOp(self::ADDRESS, static function (array $op): array {
            $op['slug'] = 'shop_destructive.new_name';

            return $op;
        });
        [$code, $out] = $this->run2('move', self::ADDRESS, ['--to' => 'shop_destructive.new_name', '--yes' => true]);
        self::assertSame(0, $code, $out);

        $overrides = json_decode((string) file_get_contents($this->overridesPath()), true)['overrides'];
        self::assertArrayNotHasKey(self::ADDRESS, $overrides);
        self::assertArrayNotHasKey('destructive_signoff', $overrides['shop_destructive.new_name'] ?? []);
    }

    public function test_rollback_does_not_restore_a_revoked_destructive_tool(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        $signedVersion = max(array_map(static fn (string $f): int => (int) substr($f, 1), $this->historyFiles()));

        self::assertSame(0, $this->review('disable', self::ADDRESS));
        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());

        try {
            $this->manager()->rollback($signedVersion, $this->actor());
        } catch (\Throwable $e) {
            self::assertStringContainsString(self::ADDRESS, $e->getMessage());
        }

        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
    }
}
