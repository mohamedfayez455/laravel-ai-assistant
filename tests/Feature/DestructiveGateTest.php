<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use MohamedFayez\AiAssistant\Confirmation\DestructiveConfig;
use MohamedFayez\AiAssistant\Review\DestructiveGate;
use MohamedFayez\AiAssistant\Review\EvidenceDigest;
use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Review\OverrideSet;
use MohamedFayez\AiAssistant\Review\SoftDeleteProbe;
use MohamedFayez\AiAssistant\Tests\DestructiveGatewayTestCase;

/**
 * ADR 0015 §2: lock A (DestructiveGate), lock B (SoftDeleteProbe), the override validation, the evidence digest and the
 * destructive config, on real discovery output of the GatewayShop destructive fixture.
 */
final class DestructiveGateTest extends DestructiveGatewayTestCase
{
    private const ADDRESS = 'shop_destructive.destroy_address';

    private const MODELS = 'Fixtures\\GatewayShop\\Models\\';

    // ------------------------------------------------------------------ lock A

    public function test_the_gate_passes_a_provable_soft_delete_with_authorization_and_ownership(): void
    {
        self::assertNull((new DestructiveGate)->refusal($this->op(self::ADDRESS)));
        self::assertTrue((new DestructiveGate)->testsSatisfied($this->op(self::ADDRESS)));
        // No test references this route: the gate still passes (the sign-off replaces the tests box).
        self::assertNull((new DestructiveGate)->refusal($this->op('shop_destructive.destroy_note')));
        self::assertFalse((new DestructiveGate)->testsSatisfied($this->op('shop_destructive.destroy_note')));
    }

    public function test_each_gate_step_has_its_own_refusal(): void
    {
        $gate = new DestructiveGate;
        $op = $this->op(self::ADDRESS);
        $edit = static function (callable $change) use ($op): array {
            return $change($op);
        };

        $cases = [
            'kind' => [$this->op('order.list'), 'destructive gate: the operation is kind=read (only kind=destructive can be published as a destructive tool)'],
            'kind unknown' => [['kind' => null] + $op, 'destructive gate: the operation is kind=unknown (only kind=destructive can be published as a destructive tool)'],
            'conflict' => [$edit(static fn (array $o): array => ['has_conflict' => true] + $o), 'destructive gate: the operation has an unresolved discovery conflict'],
            'conflict missing' => [array_diff_key($op, ['has_conflict' => 1]), 'destructive gate: the operation has an unresolved discovery conflict'],
            'cross owner' => [$edit(static function (array $o): array {
                $o['dynamic'] = ['flags' => ['cross_owner_unchecked']];

                return $o;
            }), 'destructive gate: '],
            'authorization' => [$edit(static function (array $o): array {
                $o['eligibility']['write_reasons'][] = 'No strong in-code authorization (authorize()/Gate/can) on the path.';

                return $o;
            }), 'destructive gate: No strong in-code authorization (authorize()/Gate/can) on the path.'],
            'no soft_delete' => [array_diff_key($op, ['soft_delete' => 1]), 'destructive gate: the discovery report has no soft-delete proof; re-run ai:discover'],
            'hard' => [$this->op('shop_destructive.destroy_coupon'), 'destructive gate: not a provable soft delete (hard): Coupon does not use Illuminate\\Database\\Eloquent\\SoftDeletes'],
            'verdict missing' => [$edit(static function (array $o): array {
                unset($o['soft_delete']['verdict']);

                return $o;
            }), 'destructive gate: not a provable soft delete (unknown): no reason given'],
            'contradicted by' => [$edit(static function (array $o): array {
                $o['soft_delete']['contradicted_by'] = ['tests/Feature/AddressTest.php:22'];

                return $o;
            }), 'destructive gate: runtime traces observed a SQL DELETE for this route (tests/Feature/AddressTest.php:22)'],
            'contradicted_by missing' => [$edit(static function (array $o): array {
                unset($o['soft_delete']['contradicted_by']);

                return $o;
            }), 'destructive gate: runtime traces observed a SQL DELETE for this route (unknown test)'],
        ];

        foreach ($cases as $label => [$operation, $expected]) {
            $refusal = $gate->refusal($operation);

            self::assertNotNull($refusal, $label);
            self::assertStringStartsWith($expected, (string) $refusal, $label);
        }
    }

    // ------------------------------------------------------------------ lock B

    public function test_the_probe_passes_soft_deleting_models(): void
    {
        $probe = new SoftDeleteProbe($this->gatewayShopPath());

        foreach (['Address', 'Note', 'Comment'] as $model) {
            self::assertNull($probe->refusal(self::MODELS.$model), $model);
        }

        self::assertNull($probe->refusal('\\'.self::MODELS.'Address'));
    }

    public function test_the_probe_refuses_everything_it_cannot_prove(): void
    {
        $probe = new SoftDeleteProbe($this->gatewayShopPath());

        self::assertSame('soft-delete probe: Nope\\Missing is not loadable as an Eloquent model', $probe->refusal('Nope\\Missing'));
        self::assertSame('soft-delete probe: stdClass is not loadable as an Eloquent model', $probe->refusal(\stdClass::class));
        self::assertSame('soft-delete probe: '.self::MODELS.'Coupon does not use Illuminate\\Database\\Eloquent\\SoftDeletes at runtime', $probe->refusal(self::MODELS.'Coupon'));
        self::assertSame('soft-delete probe: '.self::MODELS.'Invoice::delete() is overridden (app/Models/Invoice.php)', $probe->refusal(self::MODELS.'Invoice'));
        self::assertStringStartsWith('soft-delete probe: '.self::MODELS.'Shredder::delete() is overridden (', (string) $probe->refusal(self::MODELS.'Shredder'));
        // An interface or an abstract trait name is not a model either (fail closed, no exception).
        self::assertStringContainsString('is not loadable', (string) $probe->refusal(\Countable::class));
    }

    public function test_the_probe_refuses_a_model_that_overrides_the_soft_delete_hooks(): void
    {
        $probe = new SoftDeleteProbe;

        $forcing = new class extends Model
        {
            use SoftDeletes;

            protected function runSoftDelete()
            {
                return null;
            }
        };

        self::assertStringContainsString('::runSoftDelete() is overridden', (string) $probe->refusal(get_class($forcing)));

        $hooked = new class extends Model
        {
            use SoftDeletes;

            protected function performDeleteOnModel()
            {
                return null;
            }
        };

        self::assertStringContainsString('::performDeleteOnModel() is overridden', (string) $probe->refusal(get_class($hooked)));
    }

    // ------------------------------------------------------------------ overrides.json

    public function test_the_override_validation_of_a_destructive_sign_off(): void
    {
        $entry = $this->signoff(self::ADDRESS);
        $parse = static fn (array $e) => OverrideSet::fromArray(['schema_version' => 1, 'overrides' => [self::ADDRESS => $e]]);

        $set = $parse($entry);
        $override = $set->get(self::ADDRESS);
        self::assertNotNull($override);
        self::assertSame($entry['destructive_signoff'], $override->destructiveSignoff());
        self::assertSame(1, json_decode($set->toJson(), true)['schema_version']);

        $bad = [
            'reason too short' => ['destructive_signoff' => ['reason' => 'short'] + $entry['destructive_signoff']],
            'reason too long' => ['destructive_signoff' => ['reason' => str_repeat('x', 501)] + $entry['destructive_signoff']],
            'reason control chars' => ['destructive_signoff' => ['reason' => "A reason that is long enough\x07 with a bell"] + $entry['destructive_signoff']],
            'digest shape' => ['destructive_signoff' => ['evidence_digest' => 'sha256:abc'] + $entry['destructive_signoff']],
            'digest missing' => ['destructive_signoff' => array_diff_key($entry['destructive_signoff'], ['evidence_digest' => 1])],
            'model shape' => ['destructive_signoff' => ['model' => 'not a class!'] + $entry['destructive_signoff']],
            'model missing' => ['destructive_signoff' => array_diff_key($entry['destructive_signoff'], ['model' => 1])],
            'unknown key' => ['destructive_signoff' => $entry['destructive_signoff'] + ['extra' => 1]],
            'not an object' => ['destructive_signoff' => 'yes'],
            'no fingerprint' => array_diff_key($entry, ['fingerprint' => 1]),
            'with force_enable' => $entry + ['force_enable' => ['reason' => 'Rows are tenant-scoped by a global scope.', 'evidence_digest' => $entry['destructive_signoff']['evidence_digest']]],
            'with write_signoff' => $entry + ['write_signoff' => ['reason' => self::REASON, 'evidence_digest' => $entry['destructive_signoff']['evidence_digest']]],
            'with enabled false' => $entry + ['enabled' => false],
        ];

        foreach ($bad as $label => $broken) {
            try {
                $parse($broken);
                self::fail($label.' must be refused');
            } catch (InvalidOverrides $e) {
                self::assertStringContainsString(self::ADDRESS, $e->getMessage(), $label);
            }
        }
    }

    public function test_a_fingerprint_without_body_params_is_refused_with_a_destructive_sign_off(): void
    {
        $entry = $this->signoff(self::ADDRESS);
        unset($entry['fingerprint']['body_params']);

        $this->expectException(InvalidOverrides::class);
        OverrideSet::fromArray(['schema_version' => 1, 'overrides' => [self::ADDRESS => $entry]]);
    }

    // ------------------------------------------------------------------ evidence digest

    public function test_the_destructive_digest_is_stable_and_covers_the_soft_delete_proof(): void
    {
        $op = $this->op(self::ADDRESS);
        $digest = (new EvidenceDigest)->ofDestructive($op);

        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $digest);
        self::assertSame($digest, (new EvidenceDigest)->ofDestructive($op));
        self::assertNotSame($digest, (new EvidenceDigest)->ofWrite($op));

        // An order change of sorted lists does not matter; a content change does.
        $reordered = $op;
        $reordered['soft_delete']['trait_chain'] = array_reverse($op['soft_delete']['trait_chain']);
        self::assertSame($digest, (new EvidenceDigest)->ofDestructive($reordered));

        $changes = [
            'trait added' => static function (array $o): array {
                $o['soft_delete']['trait_chain'][] = 'App\\Models\\Concerns\\Audited';

                return $o;
            },
            'unverified trait' => static function (array $o): array {
                $o['soft_delete']['unverified'][] = 'Vendor\\Package\\Auditable';

                return $o;
            },
            'cascade note' => static function (array $o): array {
                $o['soft_delete']['cascades'][] = 'Address: delete() in a deleting/deleted hook (app/Models/Address.php)';

                return $o;
            },
            'binding note' => static function (array $o): array {
                $o['soft_delete']['binding_notes'][] = 'the route binds address by field "uuid"';

                return $o;
            },
            'model' => static function (array $o): array {
                $o['soft_delete']['model'] = 'App\\Models\\Other';

                return $o;
            },
            'verdict' => static function (array $o): array {
                $o['soft_delete']['verdict'] = 'unknown';

                return $o;
            },
            'contradiction' => static function (array $o): array {
                $o['soft_delete']['contradicted_by'] = ['tests/Feature/AddressTest.php:22'];

                return $o;
            },
            'dynamic conflict rule' => static function (array $o): array {
                $o['dynamic'] = ['contradicted_by' => ['C3']];

                return $o;
            },
            'write evidence' => static function (array $o): array {
                $o['evidence'][] = ['category' => 'authorization', 'strength' => 'conflict', 'statement' => 'x', 'source' => 'static'];

                return $o;
            },
        ];

        foreach ($changes as $label => $change) {
            self::assertNotSame($digest, (new EvidenceDigest)->ofDestructive($change($op)), $label);
        }
    }

    public function test_an_added_test_does_not_make_the_sign_off_stale(): void
    {
        $op = $this->op(self::ADDRESS);
        $digest = (new EvidenceDigest)->ofDestructive($op);

        $withTest = $op;
        $withTest['evidence'][] = ['category' => 'test', 'strength' => 'strong_inference', 'statement' => 'Referenced by tests/Feature/NewTest.php', 'source' => 'static'];

        self::assertSame($digest, (new EvidenceDigest)->ofDestructive($withTest));
    }

    // ------------------------------------------------------------------ config

    public function test_the_destructive_config_defaults_and_clamps(): void
    {
        $default = new DestructiveConfig;

        self::assertSame('ai-assistant.destructive', $default->ability());
        self::assertSame(900, $default->passwordTimeout());

        $configured = new DestructiveConfig((array) config('ai-assistant.destructive'));
        self::assertSame(900, $configured->passwordTimeout());
        self::assertSame('ai-assistant.destructive', $configured->ability());

        self::assertSame(3600, (new DestructiveConfig(['password_timeout' => 99999]))->passwordTimeout());
        self::assertSame(60, (new DestructiveConfig(['password_timeout' => 5]))->passwordTimeout());
        self::assertSame(900, (new DestructiveConfig(['password_timeout' => 'soon']))->passwordTimeout());
        self::assertSame('custom.ability', (new DestructiveConfig(['ability' => 'custom.ability']))->ability());
        self::assertSame('ai-assistant.destructive', (new DestructiveConfig(['ability' => '']))->ability());
        self::assertSame('ai-assistant.destructive', (new DestructiveConfig(['ability' => ['x']]))->ability());
    }

    public function test_the_package_config_keys_are_off_by_default(): void
    {
        $config = require dirname(__DIR__, 2).'/config/ai-assistant.php';

        self::assertFalse($config['tools']['allow_destructive']);
        self::assertSame('ai-assistant.destructive', $config['destructive']['ability']);
        self::assertSame(900, $config['destructive']['password_timeout']);
        self::assertSame(1, $config['destructive']['max_per_chat']);
    }
}
