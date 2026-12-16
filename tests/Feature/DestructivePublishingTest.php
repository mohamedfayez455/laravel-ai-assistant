<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Review\ReviewFinding;
use MohamedFayez\AiAssistant\Review\ReviewManager;
use MohamedFayez\AiAssistant\Tests\DestructiveGatewayTestCase;
use MohamedFayez\AiAssistant\Tools\OperationBinder;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * ADR 0015 §2 (publishing): four locks, all required. Discovery and publication run for real against the
 * GatewayShop destructive fixture.
 */
final class DestructivePublishingTest extends DestructiveGatewayTestCase
{
    private const ADDRESS = 'shop_destructive.destroy_address';

    private const NOTE = 'shop_destructive.destroy_note';

    /**
     * @return array<string, mixed>
     */
    private function tool(string $slug): array
    {
        $tool = $this->toolsBySlug()[$slug] ?? null;
        self::assertNotNull($tool, $slug.' must be published');

        return $tool;
    }

    private function manifestBytes(): string
    {
        return (string) file_get_contents($this->manifestPath());
    }

    /**
     * A well-formed fingerprint for a sign-off that cannot be bound (pinned to nothing that is live).
     *
     * @return array<string, mixed>
     */
    private function handFingerprint(string $slug): array
    {
        $entry = $this->op($slug)['entry_points'][0];

        return [
            'method' => 'DELETE', 'uri' => $entry['uri'], 'route_name' => $entry['name'], 'action' => $entry['controller_class'].'@'.$entry['controller_method'],
            'auth_guards' => [], 'path_params' => [], 'query_params' => [], 'body_params' => [],
        ];
    }

    // ------------------------------------------------------ off = 1.6

    public function test_with_everything_off_the_destructive_operations_are_skipped_like_1_6(): void
    {
        $golden = json_decode((string) file_get_contents($this->gatewayShopPath().'/golden/manifest.json'), true);
        $skipped = $this->skipped();

        self::assertSame('kind=destructive', $skipped[self::ADDRESS]);
        self::assertSame('kind=destructive', $skipped['order.delete']);

        foreach ($golden['skipped'] as $entry) {
            self::assertSame($entry['reason'], $skipped[$entry['slug']], $entry['slug']);
        }

        self::assertArrayNotHasKey('review_findings', $this->manifestArray());
        foreach ($this->toolsBySlug() as $tool) {
            self::assertArrayNotHasKey('kind', $tool);
        }
    }

    public function test_the_golden_tools_are_unchanged_by_the_destructive_fixture(): void
    {
        $golden = json_decode((string) file_get_contents($this->gatewayShopPath().'/golden/manifest.json'), true);
        $actual = json_decode((string) json_encode(ToolManifest::load($this->manifestPath(), ToolManifest::configuredKey())->toArray()['tools']), true);

        // The destructive routes are only skipped: every tool of the read golden is still there, byte for byte.
        foreach ($golden['tools'] as $tool) {
            self::assertContains($tool, $actual);
        }
        self::assertCount(count($golden['tools']), $actual);
    }

    public function test_switches_on_without_a_sign_off_publishes_exactly_the_same_manifest(): void
    {
        $before = $this->manifestBytes();
        $this->allowDestructive();

        self::assertSame(0, $this->publish());
        self::assertSame($before, $this->manifestBytes());
        self::assertSame('kind=destructive', $this->skipped()[self::ADDRESS]);
    }

    public function test_a_sign_off_with_the_destructive_switch_off_is_refused_with_a_finding(): void
    {
        $this->writeOverrides([self::ADDRESS => $this->signoff(self::ADDRESS)]);
        config()->set('ai-assistant.tools.allow_writes', true);
        config()->set('ai-assistant.audit.enabled', true);

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
        self::assertSame('kind=destructive', $this->skipped()[self::ADDRESS]);

        $finding = $this->findingsNow()[self::ADDRESS];
        self::assertSame(ReviewFinding::DESTRUCTIVE_REFUSED, $finding['status']);
        self::assertSame('tools.allow_destructive is off', $finding['detail']);
    }

    public function test_a_sign_off_with_writes_off_is_refused_with_a_finding(): void
    {
        $this->writeOverrides([self::ADDRESS => $this->signoff(self::ADDRESS)]);
        config()->set('ai-assistant.tools.allow_destructive', true);
        config()->set('ai-assistant.audit.enabled', true);

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
        self::assertSame(ReviewFinding::DESTRUCTIVE_REFUSED, $this->findingsNow()[self::ADDRESS]['status']);
        self::assertSame('tools.allow_writes is off', $this->findingsNow()[self::ADDRESS]['detail']);
    }

    public function test_a_sign_off_with_audit_off_is_refused_with_a_finding(): void
    {
        $this->writeOverrides([self::ADDRESS => $this->signoff(self::ADDRESS)]);
        $this->allowDestructive();
        config()->set('ai-assistant.audit.enabled', false);

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
        self::assertSame('audit.enabled is off', $this->findingsNow()[self::ADDRESS]['detail']);
    }

    // ------------------------------------------------------ publishing

    public function test_a_signed_off_soft_delete_is_published_with_the_destructive_entries(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        $tool = $this->tool(self::ADDRESS);

        self::assertSame('destructive', $tool['kind']);
        self::assertTrue($tool['confirm']);
        self::assertSame('DELETE', $tool['binding']['method']);
        self::assertSame('shop/addresses/{address}', $tool['binding']['uri']);
        self::assertSame(['address'], $tool['binding']['path_params']);
        self::assertSame([], $tool['binding']['query_params']);
        self::assertSame([], $tool['binding']['body_params']);
        self::assertSame(['model' => 'Fixtures\\GatewayShop\\Models\\Address', 'param' => 'address', 'placeholder' => 'address'], $tool['binding']['soft_delete']);
        self::assertSame(['address'], $tool['input_schema']['required']);
        self::assertFalse($tool['input_schema']['additionalProperties']);
        self::assertStringContainsString('DESTRUCTIVE', $tool['description']);
        self::assertStringContainsString('proposes DELETE shop/addresses/{address}; the Address is archived (soft-deleted) and can be restored by an administrator.', $tool['description']);
        self::assertStringContainsString('Runs only after the user confirms with their password.', $tool['description']);

        self::assertSame('developer_modified', $tool['review']['source']);
        self::assertSame(['destructive_signoff'], $tool['review']['fields']);
        self::assertSame(self::REASON, $tool['review']['destructive_signoff']['reason']);
        self::assertTrue($tool['review']['destructive_signoff']['tests']);
        self::assertSame('Fixtures\\GatewayShop\\Models\\Address', $tool['review']['destructive_signoff']['model']);
        self::assertSame($this->signoff(self::ADDRESS)['destructive_signoff']['evidence_digest'], $tool['review']['destructive_signoff']['evidence_digest']);

        $loaded = ToolManifest::load($this->manifestPath(), ToolManifest::configuredKey())->tool($tool['name']);
        self::assertNotNull($loaded);
        self::assertTrue($loaded->isWrite());
        self::assertTrue($loaded->isDestructive());
        self::assertSame(64, strlen($loaded->hash()));
    }

    public function test_a_soft_delete_without_a_test_is_published_and_records_tests_false(): void
    {
        $this->publishSignedOff(self::NOTE);

        self::assertFalse($this->tool(self::NOTE)['review']['destructive_signoff']['tests']);
        self::assertSame('Fixtures\\GatewayShop\\Models\\Note', $this->tool(self::NOTE)['binding']['soft_delete']['model']);
    }

    public function test_the_token_guard_route_is_publishable_too(): void
    {
        $this->publishSignedOff('api_shop_address.delete');

        self::assertSame(['token'], $this->tool('api_shop_address.delete')['binding']['auth_guards']);
    }

    public function test_a_soft_delete_with_a_cascade_note_is_publishable(): void
    {
        $this->publishSignedOff('shop_destructive.destroy_comment');

        self::assertSame('destructive', $this->tool('shop_destructive.destroy_comment')['kind']);
    }

    public function test_reads_and_the_golden_tools_are_unchanged_when_a_destructive_tool_is_published(): void
    {
        $before = $this->toolsBySlug();
        $this->publishSignedOff(self::ADDRESS);

        foreach ($before as $slug => $tool) {
            self::assertSame($tool, $this->toolsBySlug()[$slug]);
        }
    }

    public function test_tools_exclude_and_disable_apply_to_destructive_tools(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        config()->set('ai-assistant.tools.exclude', [self::ADDRESS]);
        self::assertSame(0, $this->publish());

        self::assertSame('excluded by tools.exclude', $this->skipped()[self::ADDRESS]);

        config()->set('ai-assistant.tools.exclude', []);
        self::assertSame(0, $this->review('disable', self::ADDRESS));
        self::assertSame(0, $this->publish());

        self::assertSame('kind=destructive', $this->skipped()[self::ADDRESS]);
        self::assertArrayNotHasKey(self::ADDRESS, json_decode((string) file_get_contents($this->overridesPath()), true)['overrides']);
    }

    // ------------------------------------------------------ never published

    /**
     * @return array<string, array{0: string, 1: string}> slug, finding detail fragment
     */
    private function refusedRoutes(): array
    {
        $bulk = ['bulk', 'not a provable soft delete (bulk)'];
        $hard = ['hard', 'not a provable soft delete (hard)'];
        $unknown = ['unknown', 'not a provable soft delete (unknown)'];

        return [
            'shop_destructive.destroy_addresses' => $bulk,
            'shop_destructive.destroy_many_addresses' => $bulk,
            'shop_destructive.destroy_each' => $bulk,
            'shop_destructive.destroy_both' => $bulk,
            'shop_destructive.purge_address' => $hard,
            'shop_destructive.truncate_addresses' => $hard,
            'shop_destructive.destroy_raw_address' => $hard,
            'shop_destructive.destroy_coupon' => $hard,
            'shop_destructive.destroy_attachment' => $hard,
            'shop_destructive.purge_quietly' => $hard,
            'shop_destructive.archive_via_service' => $unknown,
            'shop_destructive.destroy_invoice' => $unknown,
            'shop_destructive.destroy_local' => $unknown,
            'shop_destructive.destroy_quietly' => $unknown,
            'shop_destructive.destroy_or_fail' => $unknown,
        ];
    }

    public function test_a_hand_written_sign_off_never_publishes_a_hard_bulk_or_unknown_operation(): void
    {
        foreach ($this->refusedRoutes() as $slug => [$verdict, $fragment]) {
            $op = $this->op($slug);
            $this->writeOverrides([$slug => [
                'destructive_signoff' => ['reason' => self::REASON, 'evidence_digest' => 'sha256:'.str_repeat('0', 64), 'model' => $op['soft_delete']['model'] ?? 'Fixtures\\GatewayShop\\Models\\Address'],
                'fingerprint' => $this->handFingerprint($slug),
            ]]);
            $this->allowDestructive();

            $code = $this->publish();
            self::assertSame(0, $code, $slug.': '.Artisan::output());
            self::assertArrayNotHasKey($slug, $this->toolsBySlug(), $slug);
            self::assertSame('kind=destructive', $this->skipped()[$slug], $slug);

            $finding = $this->findingsNow()[$slug];
            self::assertSame(ReviewFinding::DESTRUCTIVE_REFUSED, $finding['status'], $slug);
            // The write gate's reasons (ownership, authorization) come first; the soft-delete proof after them.
            $needsAuthorization = str_contains(implode(' ', $this->op($slug)['eligibility']['write_reasons']), 'No strong');
            self::assertStringContainsString('destructive gate: '.($needsAuthorization ? 'No strong' : $fragment), $finding['detail'], $slug);
        }
    }

    public function test_a_post_archive_route_and_a_mixed_verb_route_are_never_published(): void
    {
        foreach (['shop_destructive.archive_address' => 'route not bindable: destructive route must be DELETE only', 'shop_destructive.destroy_mixed_note' => 'route not bindable: destructive route must be DELETE only'] as $slug => $why) {
            $entry = $this->signoff(self::ADDRESS);
            $entry['fingerprint'] = $this->handFingerprint($slug);
            $this->writeOverrides([$slug => $entry]);
            $this->allowDestructive();

            self::assertSame(0, $this->publish(), $slug);
            self::assertArrayNotHasKey($slug, $this->toolsBySlug(), $slug);
            self::assertSame($why, $this->findingsNow()[$slug]['detail'] ?? null, $slug);
        }
    }

    public function test_the_gate_reasons_use_the_adr_strings(): void
    {
        $this->allowDestructive();
        $cases = [
            'shop_destructive.destroy_invoice' => 'destructive gate: not a provable soft delete (unknown): Invoice (or app/Models/Invoice.php:',
            'shop_destructive.purge_address' => 'destructive gate: not a provable soft delete (hard): forceDelete() is called on the analyzed path (app/Http/Controllers/ShopDestructiveController.php:',
            'order.delete' => 'destructive gate: not a provable soft delete (hard): Order does not use Illuminate\\Database\\Eloquent\\SoftDeletes',
        ];

        foreach ($cases as $slug => $text) {
            $this->writeOverrides([$slug => [
                'destructive_signoff' => ['reason' => self::REASON, 'evidence_digest' => 'sha256:'.str_repeat('1', 64), 'model' => 'Fixtures\\GatewayShop\\Models\\Order'],
                'fingerprint' => $this->handFingerprint($slug),
            ]]);
            self::assertSame(0, $this->publish());
            self::assertStringStartsWith($text, $this->findingsNow()[$slug]['detail'], $slug);
        }
    }

    public function test_a_contradicted_operation_is_refused_by_the_gate(): void
    {
        $this->editOp(self::ADDRESS, static function (array $op): array {
            $op['soft_delete']['verdict'] = 'contradicted';
            $op['soft_delete']['contradicted_by'] = ['tests/Feature/AddressTest.php:12'];

            return $op;
        });
        $entry = $this->signoff(self::ADDRESS);
        $this->writeOverrides([self::ADDRESS => $entry]);
        $this->allowDestructive();

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
        self::assertStringStartsWith('destructive gate: not a provable soft delete (contradicted)', $this->findingsNow()[self::ADDRESS]['detail']);

        // Even with the verdict restored, a recorded SQL DELETE observation refuses it.
        $this->editOp(self::ADDRESS, static function (array $op): array {
            $op['soft_delete']['verdict'] = 'soft';

            return $op;
        });
        self::assertSame(0, $this->publish());
        self::assertSame('destructive gate: runtime traces observed a SQL DELETE for this route (tests/Feature/AddressTest.php:12)', $this->findingsNow()[self::ADDRESS]['detail']);
    }

    public function test_an_operation_with_a_discovery_conflict_or_without_authorization_is_refused(): void
    {
        $this->allowDestructive();

        // The raw delete has neither authorization nor a soft-delete proof; the hand-built sign-off must not publish it.
        $this->editOp(self::ADDRESS, static function (array $op): array {
            $op['has_conflict'] = true;

            return $op;
        });
        $this->writeOverrides([self::ADDRESS => $this->signoff(self::ADDRESS)]);
        self::assertSame(0, $this->publish());
        self::assertSame('destructive gate: the operation has an unresolved discovery conflict', $this->findingsNow()[self::ADDRESS]['detail']);

        $this->editOp(self::ADDRESS, static function (array $op): array {
            $op['has_conflict'] = false;
            $op['eligibility']['write_reasons'][] = 'No strong in-code authorization (authorize()/Gate/can) on the path.';

            return $op;
        });
        self::assertSame(0, $this->publish());
        self::assertStringStartsWith('destructive gate: No strong in-code authorization', $this->findingsNow()[self::ADDRESS]['detail']);
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
    }

    public function test_the_probe_refuses_a_model_that_is_not_soft_deleting_at_runtime(): void
    {
        $this->allowDestructive();
        // Statically soft; at runtime a constant-driven $forceDeleting makes the model hard-delete.
        $slug = 'shop_destructive.destroy_shredder';
        $entry = $this->signoff($slug);
        $this->writeOverrides([$slug => $entry]);

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey($slug, $this->toolsBySlug());
        self::assertSame(ReviewFinding::DESTRUCTIVE_REFUSED, $this->findingsNow()[$slug]['status']);
        self::assertSame('soft-delete probe: Fixtures\\GatewayShop\\Models\\Shredder::delete() is overridden (Shredding.php)', $this->findingsNow()[$slug]['detail']);
    }

    public function test_a_stale_sign_off_is_not_published(): void
    {
        $this->allowDestructive();
        $this->writeOverrides([self::ADDRESS => $this->signoff(self::ADDRESS)]);

        // The soft-delete evidence changes after the sign-off (a new cascade note).
        $this->editOp(self::ADDRESS, static function (array $op): array {
            $op['soft_delete']['cascades'][] = 'Address: delete() in a deleting/deleted hook (app/Models/Address.php)';

            return $op;
        });

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
        self::assertSame('stale', $this->findingsNow()[self::ADDRESS]['status']);
    }

    public function test_a_changed_route_fingerprint_is_not_published(): void
    {
        $this->allowDestructive();
        $entry = $this->signoff(self::ADDRESS);
        $entry['fingerprint']['uri'] = 'shop/addresses/{address}/other';
        $this->writeOverrides([self::ADDRESS => $entry]);

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
        self::assertSame('stale', $this->findingsNow()[self::ADDRESS]['status']);
    }

    public function test_a_destructive_sign_off_on_another_kind_is_never_a_tool(): void
    {
        $this->allowDestructive();
        $entry = $this->signoff(self::ADDRESS);
        $entry['fingerprint'] = $this->handFingerprint('shop_destructive.restore_address');
        $this->writeOverrides(['shop_destructive.restore_address' => $entry]);

        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey('shop_destructive.restore_address', $this->toolsBySlug());
        self::assertSame('the operation is not a read; the override has no effect', $this->findingsNow()['shop_destructive.restore_address']['detail']);
    }

    public function test_an_unkeyed_install_refuses_to_publish_a_destructive_tool(): void
    {
        $this->allowDestructive();
        $this->writeOverrides([self::ADDRESS => $this->signoff(self::ADDRESS)]);
        config()->set('app.key', '');
        $this->app->forgetInstance(ReviewManager::class);

        $this->publish();

        // Whatever publishing does without a key, no destructive tool is ever in a manifest.
        foreach ($this->manifestArray()['tools'] as $tool) {
            self::assertNotSame(self::ADDRESS, $tool['slug']);
        }
        self::assertSame('the manifest is not signed (app.key is empty)', $this->findingsNow()[self::ADDRESS]['detail'] ?? null);
    }

    public function test_a_route_that_takes_other_required_input_cannot_be_bound(): void
    {
        $this->editOp(self::ADDRESS, static function (array $op): array {
            $op['parameters'][] = ['name' => 'confirm_text', 'source' => 'form_request', 'required' => true, 'type' => 'string'];

            return $op;
        });

        [$bound, $why] = (new OperationBinder($this->app['router']))->bindDestructive($this->op(self::ADDRESS));

        self::assertNull($bound);
        self::assertSame('destructive route takes required input other than path parameters: confirm_text', $why);
    }

    public function test_the_tool_registry_does_not_offer_a_destructive_tool_in_this_build(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        $name = $this->tool(self::ADDRESS)['name'];

        $registry = $this->app->make(ToolRegistry::class);

        self::assertNull($registry->find($name));
        self::assertNotContains($name, array_map(static fn ($t): string => $t->name, $registry->all()));
        // The signed manifest still carries it (that is what publishing is for).
        self::assertNotNull($registry->manifest()->tool($name));
    }

    // ------------------------------------------------------ rollback

    public function test_rollback_to_a_version_with_a_destructive_tool_drops_it_once_the_sign_off_is_revoked(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        $signed = max(array_map(static fn (string $f): int => (int) substr($f, 1), $this->historyFiles()));

        self::assertSame(0, $this->review('disable', self::ADDRESS));
        self::assertSame(0, $this->publish());
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());

        // Without --allow-drops the rollback is refused; with it, the revoked tool is dropped, never restored.
        try {
            $this->manager()->rollback($signed, $this->actor());
            self::fail('the rollback must refuse a revoked destructive tool');
        } catch (ReviewRefused $e) {
            self::assertStringContainsString(self::ADDRESS, $e->getMessage());
        }
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());

        $result = $this->manager()->rollback($signed, $this->actor(), true);
        self::assertSame([self::ADDRESS], array_column($result->dropped, 'slug'));
        self::assertArrayNotHasKey(self::ADDRESS, $this->toolsBySlug());
    }

    public function test_rollback_keeps_a_destructive_tool_that_is_still_signed_off_and_live(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        $signed = max(array_map(static fn (string $f): int => (int) substr($f, 1), $this->historyFiles()));

        $this->manager()->rollback($signed, $this->actor());

        self::assertArrayHasKey(self::ADDRESS, $this->toolsBySlug());
    }

    // ------------------------------------------------------ tamper

    public function test_a_tampered_destructive_tool_entry_is_refused_by_the_manifest_loader(): void
    {
        $this->publishSignedOff(self::ADDRESS);
        $name = $this->tool(self::ADDRESS)['name'];

        $edits = [
            'method POST' => static function (array $t): array {
                $t['binding']['method'] = 'POST';

                return $t;
            },
            'soft_delete dropped' => static function (array $t): array {
                unset($t['binding']['soft_delete']);

                return $t;
            },
            'kind write' => static function (array $t): array {
                $t['kind'] = 'write';

                return $t;
            },
            'kind read' => static function (array $t): array {
                unset($t['kind'], $t['confirm']);

                return $t;
            },
            'body params added' => static function (array $t): array {
                $t['binding']['body_params'] = ['x'];

                return $t;
            },
            'sign-off removed' => static function (array $t): array {
                unset($t['review']['destructive_signoff']);

                return $t;
            },
            'sign-off model differs' => static function (array $t): array {
                $t['review']['destructive_signoff']['model'] = 'App\\Models\\Other';

                return $t;
            },
            'confirm false' => static function (array $t): array {
                $t['confirm'] = false;

                return $t;
            },
            'forced' => static function (array $t): array {
                $t['review']['forced'] = true;

                return $t;
            },
        ];

        foreach ($edits as $label => $edit) {
            $manifest = $this->manifestArray();
            foreach ($manifest['tools'] as $i => $t) {
                if ($t['name'] === $name) {
                    $manifest['tools'][$i] = $edit($t);
                }
            }

            $path = $this->dir.'/tampered.json';
            file_put_contents($path, json_encode($manifest));

            try {
                ToolManifest::load($path, ToolManifest::configuredKey());
                self::fail($label.' must be refused');
            } catch (ManifestInvalid $e) {
                self::assertNotSame('', $e->getMessage(), $label);
            }
        }
    }

    public function test_an_unkeyed_manifest_carrying_a_destructive_tool_is_refused(): void
    {
        $this->publishSignedOff(self::ADDRESS);

        $this->expectException(ManifestInvalid::class);
        ToolManifest::load($this->manifestPath(), null);
    }
}
