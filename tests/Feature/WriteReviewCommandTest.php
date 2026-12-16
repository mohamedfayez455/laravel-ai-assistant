<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Tests\WriteGatewayTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `ai:review` flows for writes (ADR 0013 §1.B): enable --reason, display, list --status=write, disable, accept, reset.
 */
final class WriteReviewCommandTest extends WriteGatewayTestCase
{
    private const UPDATE = 'shop_write.update';

    private const CREATE = 'shop_write.create';

    private const REASON = 'Owner-only update; the policy checks ownership; no tests yet (ticket OPS-91).';

    /**
     * @param  array<string, mixed>  $options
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

    // ------------------------------------------------------------- enable

    public function test_enable_signs_a_write_off_pins_the_route_and_the_digest_and_publishes_it(): void
    {
        $this->allowWrites();
        [$code, $out] = $this->run2('enable', self::UPDATE, ['--reason' => self::REASON, '--yes' => true, '--by' => 'jane']);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Saved.', $out);
        self::assertStringContainsString('would run: PATCH shop/orders/{order} with body fields [note, status]', $out);
        self::assertStringContainsString('NO TESTS — your sign-off replaces them', $out);
        self::assertStringContainsString('authorization', $out);
        self::assertStringContainsString('ownership', $out);

        $ov = $this->overrideOf(self::UPDATE);
        self::assertSame(self::REASON, $ov['write_signoff']['reason']);
        self::assertSame($this->signoff(self::UPDATE)['write_signoff']['evidence_digest'], $ov['write_signoff']['evidence_digest']);
        self::assertSame($this->signoff(self::UPDATE)['fingerprint'], $ov['fingerprint']);
        self::assertSame('jane', $ov['reviewed_by']);
        self::assertArrayNotHasKey('enabled', $ov);

        self::assertSame(0, $this->publish());
        self::assertSame('write', $this->toolsBySlug()[self::UPDATE]['kind']);

        // The journal records it with the reason.
        $entry = $this->manager()->history(self::UPDATE)[0];
        self::assertSame('write_signoff', $entry['action']);
        self::assertSame(self::REASON, $entry['reason']);
    }

    public function test_enable_on_a_write_with_tests_says_so(): void
    {
        $this->allowWrites();
        [$code, $out] = $this->run2('enable', self::CREATE, ['--reason' => self::REASON, '--yes' => true]);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('tests: satisfied by discovered evidence', $out);
        self::assertStringNotContainsString('NO TESTS', $out);
    }

    public function test_enable_asks_for_confirmation_and_aborts_without_it(): void
    {
        $this->allowWrites();
        [$code, $out] = $this->run2('enable', self::UPDATE, ['--reason' => self::REASON]);

        self::assertSame(1, $code);
        self::assertStringContainsString('Aborted.', $out);
        self::assertNull($this->overridesBytes());
    }

    public function test_enable_on_a_read_is_exactly_the_old_enable(): void
    {
        $this->allowWrites();
        [$code, $out] = $this->run2('enable', 'order.list');

        self::assertSame(0, $code, $out);
        self::assertSame(['enabled' => true], array_intersect_key($this->overrideOf('order.list'), ['enabled' => 1]));
        self::assertArrayNotHasKey('write_signoff', $this->overrideOf('order.list'));
    }

    /**
     * @return array<string, array{0: ?string, 1: string}> reason option, expected message fragment
     */
    public static function badReasons(): array
    {
        return [
            'missing' => [null, 'writes need --reason'],
            'empty' => ['   ', 'writes need --reason'],
            'short' => ['too short', 'writes need --reason'],
        ];
    }

    /** @dataProvider badReasons */
    #[DataProvider('badReasons')]
    public function test_enable_on_a_write_needs_a_real_reason(?string $reason, string $message): void
    {
        $this->allowWrites();
        [$code, $out] = $this->run2('enable', self::UPDATE, ['--yes' => true] + ($reason !== null ? ['--reason' => $reason] : []));

        self::assertSame(1, $code);
        self::assertStringContainsString($message, $out);
        self::assertNull($this->overridesBytes());
    }

    public function test_the_manager_refuses_a_short_or_control_character_reason(): void
    {
        $this->allowWrites();

        foreach (['too short', str_repeat('x', 501), "A reason with a\nnewline in it, long enough."] as $reason) {
            try {
                $this->manager()->signOffWrite(self::UPDATE, $reason, $this->actor());
                self::fail('Expected ReviewRefused');
            } catch (ReviewRefused $e) {
                self::assertStringContainsString('20-500 characters', $e->getMessage());
            }
        }

        self::assertNull($this->overridesBytes());
    }

    public function test_enable_refuses_when_writes_are_off_or_the_key_is_missing(): void
    {
        [$code, $out] = $this->run2('enable', self::UPDATE, ['--reason' => self::REASON, '--yes' => true]);
        self::assertSame(1, $code);
        self::assertStringContainsString('tools.allow_writes is false', $out);
        self::assertNull($this->overridesBytes());

        $this->allowWrites();
        config()->set('app.key', '');
        [$code, $out] = $this->run2('enable', self::UPDATE, ['--reason' => self::REASON, '--yes' => true]);
        self::assertSame(1, $code);
        self::assertStringContainsString('app.key is empty', $out);
        self::assertNull($this->overridesBytes());
    }

    /**
     * @return array<string, array{0: string, 1: ?callable, 2: string}> slug, report edit, message fragment
     */
    public static function unsignable(): array
    {
        return [
            'no authorization' => ['shop_write.feedback', null, 'No strong in-code authorization'],
            'destructive' => ['order.delete', null, 'destructive operations need --destructive and --reason'],
            'unknown' => [self::UPDATE, static fn (array $op): array => ['kind' => 'unknown'] + $op, 'kind=unknown'],
            'conflicted' => [self::UPDATE, static fn (array $op): array => ['has_conflict' => true] + $op, 'unresolved discovery conflict'],
            'cross owner unchecked' => [self::UPDATE, static function (array $op): array {
                $op['dynamic'] = ['flags' => ['cross_owner_unchecked']];

                return $op;
            }, 'non-owner'],
            'mixed verb' => ['shop_write.mixed', null, 'mixed-verb write route'],
            'unbindable bulk' => ['shop_write.bulk', null, 'required input cannot be expressed'],
        ];
    }

    /** @dataProvider unsignable */
    #[DataProvider('unsignable')]
    public function test_enable_refuses_what_must_never_be_published_naming_the_gate(string $slug, ?callable $edit, string $message): void
    {
        $this->allowWrites();
        if ($edit !== null) {
            $this->editOp($slug, $edit);
        }
        $before = $this->overridesBytes();

        [$code, $out] = $this->run2('enable', $slug, ['--reason' => self::REASON, '--yes' => true]);

        self::assertSame(1, $code, $out);
        self::assertStringContainsString($message, $out);
        self::assertSame($before, $this->overridesBytes(), 'overrides.json must be byte-unchanged');
        self::assertSame([], array_filter($this->manager()->history($slug), static fn (array $e): bool => ($e['type'] ?? '') === 'review_action' && ($e['action'] ?? '') === 'write_signoff'));
    }

    // ------------------------------------------------------------ display

    public function test_show_and_list_describe_writes(): void
    {
        $this->allowWrites();
        $this->run2('enable', self::UPDATE, ['--reason' => self::REASON, '--yes' => true]);

        [$code, $out] = $this->run2('show', self::UPDATE);
        self::assertSame(0, $code);
        self::assertStringContainsString('Write: signed_off', $out);
        self::assertStringContainsString('Write sign-off reason (developer assertion', $out);
        self::assertStringContainsString(self::REASON, $out);

        [$code, $out] = $this->run2('list', null, ['--status' => ['write']]);
        self::assertSame(0, $code);
        foreach ([[self::UPDATE, 'signed_off'], [self::CREATE, 'candidate'], ['shop_write.feedback', 'ineligible'], ['shop_write.mixed', 'candidate'], ['shop_write.bulk', 'candidate']] as [$slug, $state]) {
            self::assertMatchesRegularExpression('/'.preg_quote($slug, '/').'\s+\|\s+'.$state.'\b/', $out, $slug);
        }
        self::assertStringNotContainsString('order.list', $out);

        [, $json] = $this->run2('list', null, ['--status' => ['write'], '--json' => true]);
        $items = array_column(json_decode($json, true), null, 'slug');
        self::assertSame('signed_off', $items[self::UPDATE]['write']['state']);
        self::assertFalse($items[self::UPDATE]['write']['tests']);
        self::assertTrue($items[self::CREATE]['write']['tests']);
        self::assertStringContainsString('No strong in-code authorization', $items['shop_write.feedback']['write']['refusal']);
    }

    public function test_with_writes_off_review_output_for_writes_is_the_1_4_output(): void
    {
        [, $json] = $this->run2('list', null, ['--all' => true, '--json' => true]);

        foreach (json_decode($json, true) as $item) {
            self::assertArrayNotHasKey('write', $item, $item['slug']);
        }

        [, $out] = $this->run2('show', self::UPDATE);
        self::assertStringNotContainsString('Write:', $out);
    }

    // ------------------------------------------- disable, accept, reset, stale

    public function test_disable_drops_the_sign_off_and_reset_removes_the_override(): void
    {
        $this->allowWrites();
        $this->run2('enable', self::UPDATE, ['--reason' => self::REASON, '--yes' => true]);
        self::assertSame(0, $this->publish());
        self::assertArrayHasKey(self::UPDATE, $this->toolsBySlug());

        self::assertSame(0, $this->review('disable', self::UPDATE));
        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::UPDATE, $this->toolsBySlug());
        self::assertArrayNotHasKey(self::UPDATE, json_decode((string) $this->overridesBytes(), true)['overrides']);

        $this->run2('enable', self::UPDATE, ['--reason' => self::REASON, '--yes' => true]);
        self::assertSame(0, $this->review('reset', self::UPDATE));
        self::assertArrayNotHasKey(self::UPDATE, json_decode((string) $this->overridesBytes(), true)['overrides']);
    }

    public function test_a_stale_sign_off_needs_accept_which_re_pins_and_keeps_the_reason(): void
    {
        $this->allowWrites();
        $this->run2('enable', self::UPDATE, ['--reason' => self::REASON, '--yes' => true]);

        $this->editOp(self::UPDATE, static function (array $op): array {
            foreach ($op['evidence'] as $i => $e) {
                if ($e['category'] === 'authorization') {
                    $op['evidence'][$i]['statement'] .= ' (changed)';
                }
            }

            return $op;
        });

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::UPDATE, $this->toolsBySlug());
        [, $out] = $this->run2('show', self::UPDATE);
        self::assertStringContainsString('Override: stale', $out);

        // Signing off again does not silently un-stale it.
        [$code, $out] = $this->run2('enable', self::UPDATE, ['--reason' => 'A different but long enough reason.', '--yes' => true]);
        self::assertSame(1, $code);
        self::assertStringContainsString('ai:review accept', $out);

        $oldDigest = $this->overrideOf(self::UPDATE)['write_signoff']['evidence_digest'];
        [$code, $out] = $this->run2('accept', self::UPDATE, ['--yes' => true]);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('evidence digest', $out);

        $ov = $this->overrideOf(self::UPDATE);
        self::assertNotSame($oldDigest, $ov['write_signoff']['evidence_digest']);
        self::assertSame(self::REASON, $ov['write_signoff']['reason']);
        self::assertSame($this->signoff(self::UPDATE)['write_signoff']['evidence_digest'], $ov['write_signoff']['evidence_digest']);

        self::assertSame(0, $this->publish(['--strict' => true]));
        self::assertArrayHasKey(self::UPDATE, $this->toolsBySlug());
    }

    public function test_accept_refuses_a_write_that_no_longer_passes_the_gate(): void
    {
        $this->allowWrites();
        $this->run2('enable', self::UPDATE, ['--reason' => self::REASON, '--yes' => true]);
        $this->editOp(self::UPDATE, static fn (array $op): array => ['has_conflict' => true] + $op);

        [$code, $out] = $this->run2('accept', self::UPDATE, ['--yes' => true]);

        self::assertSame(1, $code);
        self::assertStringContainsString('unresolved discovery conflict', $out);
    }

    public function test_a_fresh_sign_off_can_be_renewed_with_a_new_reason(): void
    {
        $this->allowWrites();
        $this->run2('enable', self::UPDATE, ['--reason' => self::REASON, '--yes' => true]);
        [$code] = $this->run2('enable', self::UPDATE, ['--reason' => 'Renewed after the quarterly access review.', '--yes' => true]);

        self::assertSame(0, $code);
        self::assertSame('Renewed after the quarterly access review.', $this->overrideOf(self::UPDATE)['write_signoff']['reason']);
    }

    public function test_edit_and_force_still_refuse_writes(): void
    {
        $this->allowWrites();

        foreach ([['edit', ['--description' => 'x']], ['force', ['--reason' => 'A reason that is long enough here.', '--yes' => true]]] as [$action, $options]) {
            [$code, $out] = $this->run2($action, self::UPDATE, $options);
            self::assertSame(1, $code, $action);
            self::assertStringContainsString('not a read operation', $out);
        }

        self::assertNull($this->overridesBytes());
    }

    public function test_strict_counts_write_refused_findings(): void
    {
        $this->writeOverrides([self::UPDATE => $this->signoff(self::UPDATE)]);
        // Writes off: the sign-off is refused with a finding, and --strict fails on it.
        self::assertSame(1, $this->publish(['--strict' => true]));
        self::assertStringContainsString('write_refused', Artisan::output());
        $this->allowWrites();
        self::assertSame(0, $this->publish(['--strict' => true]));
    }

    public function test_publish_prints_the_write_method_and_warns_about_an_unusable_store(): void
    {
        $this->publishSignedOff(self::UPDATE);
        $this->publish(['--dry-run' => true]);
        self::assertStringNotContainsString('will stay hidden', Artisan::output());

        config()->set('cache.stores.nothing', ['driver' => 'null']);
        config()->set('ai-assistant.confirmations.store', 'nothing');
        $this->run2('disable', self::UPDATE);
        $this->writeOverrides([self::UPDATE => $this->signoff(self::UPDATE)]);
        $this->publish();
        $out = Artisan::output();

        self::assertStringContainsString('PATCH shop/orders/{order}', $out);
        self::assertStringContainsString('[write, user confirms]', $out);
        self::assertStringContainsString('Write tools are published but will stay hidden until the confirmation store is usable', $out);
    }
}
