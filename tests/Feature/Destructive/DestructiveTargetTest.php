<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Destructive;

use Fixtures\GatewayShop\Models\Address;
use Fixtures\GatewayShop\Models\UserAddress;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use MohamedFayez\AiAssistant\Audit\Events\WriteProposed;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationSigner;
use MohamedFayez\AiAssistant\Confirmation\DestructiveTargetLoader;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Confirmation\PendingConfirmation;
use MohamedFayez\AiAssistant\Contracts\Runtime\DestructiveTargetLabeler;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Tests\DestructiveRuntimeTestCase;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * ADR 0015 §4: what the user is shown about the record a deletion targets (the host's label, or model and key), the
 * route placeholder that keys it (`user_address`, not `$userAddress`), and what the event views carry when
 * `destructive.log_target_key` is off.
 */
final class DestructiveTargetTest extends DestructiveRuntimeTestCase
{
    private const USER_ADDRESS = 'shop_destructive.destroy_user_address';

    protected array $signed = [self::ADDRESS, self::NOTE, self::USER_ADDRESS];

    /** @var list<array{string, string}> */
    private array $labelled = [];

    private function bindLabeler(?string $label = null, bool $throws = false): void
    {
        $this->labelled = [];
        $test = $this;

        $this->app->bind(DestructiveTargetLabeler::class, static function () use ($test, $label, $throws): DestructiveTargetLabeler {
            return new class($test, $label, $throws) implements DestructiveTargetLabeler
            {
                public function __construct(private DestructiveTargetTest $test, private ?string $label, private bool $throws) {}

                public function label(Model $record, Authenticatable $user): ?string
                {
                    $this->test->recordLabelCall(get_class($record).'#'.$record->getKey(), (string) $user->getAuthIdentifier());

                    if ($this->throws) {
                        throw new \RuntimeException('boom');
                    }

                    return $this->label ?? (string) $record->getAttribute('line1');
                }
            };
        });
    }

    public function recordLabelCall(string $record, string $user): void
    {
        $this->labelled[] = [$record, $user];
    }

    // ------------------------------------------------------------ M3: the target card

    public function test_without_a_labeler_the_card_shows_the_model_and_the_key_in_a_target_field(): void
    {
        $c = $this->proposeDelete();
        $id = $this->aliceAddress->id;

        self::assertSame('DELETE shop/addresses/'.$id.' — archive Address', $c->summary);
        self::assertSame([['name' => 'target', 'value' => 'Address #'.$id, 'description' => 'The record that will be archived']], $c->fields);
        self::assertSame(['model' => 'Address', 'param' => 'address', 'key' => (string) $id], $c->toPublicArray()['target']);
        self::assertArrayNotHasKey('label', $c->target);
        self::assertSame([], $this->labelled);
    }

    public function test_a_bound_labeler_is_given_the_record_the_route_binds_and_its_label_is_shown_and_signed(): void
    {
        $this->bindLabeler();
        $c = $this->proposeDelete();
        $id = $this->aliceAddress->id;

        self::assertSame([[Address::class.'#'.$id, (string) $this->alice->id]], $this->labelled);
        self::assertSame('DELETE shop/addresses/'.$id.' — archive Address "1 Alice Street"', $c->summary);
        self::assertSame('Address #'.$id.' — 1 Alice Street', $c->fields[0]['value']);
        self::assertSame(['model' => 'Address', 'param' => 'address', 'key' => (string) $id, 'label' => '1 Alice Street'], $c->toPublicArray()['target']);

        // The label survives the store (and its MAC), and is part of what the MAC covers.
        $stored = $this->store()->read($c->id);
        self::assertSame('1 Alice Street', $stored->target['label']);

        $signer = new ConfirmationSigner(ToolManifest::configuredKey());
        $sealed = $signer->seal($c->toRecord());
        self::assertTrue($signer->verify($sealed));

        $tampered = $sealed;
        $tampered['target']['label'] = 'Somebody else';
        self::assertFalse($signer->verify($tampered));

        $stripped = $sealed;
        unset($stripped['target']['label']);
        self::assertFalse($signer->verify($stripped));
    }

    public function test_the_label_is_cleaned_and_capped(): void
    {
        self::assertSame('Home 12 Main St', DestructiveTargetLoader::clean("Home\n\x07\t12\u{202E} Main   St"));
        self::assertNull(DestructiveTargetLoader::clean("\n\t \x00"));
        self::assertNull(DestructiveTargetLoader::clean(42));

        $long = DestructiveTargetLoader::clean(str_repeat('é', 200));
        self::assertSame(80, mb_strlen((string) $long));
        self::assertStringEndsWith('…', (string) $long);

        $this->bindLabeler("Evil\nDELETE shop/addresses/1 — archive Address\x07");
        $c = $this->proposeDelete();

        self::assertSame('Evil DELETE shop/addresses/1 — archive Address', $c->target['label']);
    }

    public function test_a_record_the_route_cannot_load_refuses_the_proposal_as_not_found(): void
    {
        $this->bindLabeler();
        $gone = Address::create(['user_id' => $this->alice->id, 'line1' => 'gone']);
        $gone->delete();

        foreach ([$gone->id, 999999] as $id) {
            try {
                $this->mgr()->propose($this->toolName(), ['address' => $id], $this->ctx());
                self::fail('not found');
            } catch (ConfirmationRefused $e) {
                self::assertSame('not_found', $e->status);
                self::assertSame('Record not found.', $e->getMessage());
            }
        }

        self::assertSame([], $this->labelled);
    }

    public function test_a_labeler_that_throws_refuses_the_proposal(): void
    {
        $this->bindLabeler(null, true);

        try {
            $this->proposeDelete();
            self::fail('refused');
        } catch (ConfirmationRefused $e) {
            self::assertSame('not_found', $e->status);
        }
    }

    public function test_a_user_the_admin_gate_refuses_never_reaches_the_lookup(): void
    {
        $this->bindLabeler();

        try {
            $this->proposeDelete($this->bobAddress, null, $this->bob);
            self::fail('forbidden');
        } catch (ConfirmationRefused $e) {
            self::assertSame('destructive_forbidden', $e->status);
        }

        self::assertSame([], $this->labelled);
    }

    public function test_the_shared_route_keeps_no_model_after_the_lookup(): void
    {
        $this->bindLabeler();
        $this->proposeDelete();

        $route = $this->app['router']->getRoutes()->getByName('shop.addresses.destroy');
        self::assertFalse($route->hasParameters() && $route->parameter('address') instanceof Model);
    }

    // ------------------------------------------------------ L2: the placeholder keys the target

    public function test_a_camel_case_action_parameter_behind_a_snake_case_placeholder_proposes_confirms_and_deletes(): void
    {
        $row = UserAddress::create(['user_id' => $this->alice->id, 'line1' => '9 Camel Road']);
        $tool = $this->toolsBySlug()[self::USER_ADDRESS];

        self::assertSame(['model' => UserAddress::class, 'param' => 'userAddress', 'placeholder' => 'user_address'], $tool['binding']['soft_delete']);
        self::assertSame(['user_address'], $tool['binding']['path_params']);

        $c = $this->mgr()->propose($tool['name'], ['user_address' => $row->id], $this->ctx());

        self::assertSame('user_address', $c->target['param']);
        self::assertSame((string) $row->id, $c->target['key']);
        self::assertSame('DELETE shop/user-addresses/'.$row->id.' — archive UserAddress', $c->summary);

        $this->confirmHttp($c->id, null, $this->passwordConfirmedNow())->assertOk()->assertJsonPath('performed', 'yes');

        self::assertNotNull(UserAddress::withTrashed()->find($row->id)->deleted_at);
    }

    public function test_the_manifest_refuses_a_destructive_entry_whose_placeholder_is_not_a_path_parameter(): void
    {
        $entry = $this->toolsBySlug()[self::ADDRESS];

        foreach ([['placeholder' => 'other'], ['placeholder' => ''], ['placeholder' => null]] as $change) {
            $bad = $entry;
            $bad['binding']['soft_delete'] = array_merge($bad['binding']['soft_delete'], $change);

            try {
                ToolDefinition::fromArray($bad);
                self::fail('malformed');
            } catch (ManifestInvalid) {
                self::assertTrue(true);
            }
        }

        $missing = $entry;
        unset($missing['binding']['soft_delete']['placeholder']);

        $this->expectException(ManifestInvalid::class);
        ToolDefinition::fromArray($missing);
    }

    // ------------------------------------------------- L3: log_target_key = false in the views

    public function test_with_log_target_key_off_no_event_view_or_audit_line_carries_the_key_or_a_bare_digest(): void
    {
        config()->set('ai-assistant.destructive.log_target_key', false);
        $this->bindLabeler('Private label');

        $c = $this->proposeDelete();
        $id = (string) $this->aliceAddress->id;
        $bare = hash('sha256', PendingConfirmation::canonicalJson(['address' => $this->aliceAddress->id]));

        [$event] = $this->events(WriteProposed::class);
        $view = $event->confirmation;

        self::assertSame('DELETE — archive Address', $view->summary);
        self::assertNull($view->target['key']);
        self::assertSame('', $view->payloadSha256);
        self::assertNotNull($view->payloadHmac);

        $array = $view->toArray();
        self::assertArrayNotHasKey('payload_sha256', $array);
        self::assertNotSame($bare, $array['payload_hmac']);

        $everything = json_encode([$array, $event->record], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString($bare, $everything);
        self::assertStringNotContainsString('Private label', $everything);
        self::assertStringNotContainsString('shop/addresses/'.$id, $everything);
        self::assertStringNotContainsString('"target_key"', $everything);
        self::assertStringNotContainsString($id.'"', json_encode($array['target']));

        $line = $this->auditLines('write_proposed')[0];
        self::assertArrayNotHasKey('target_key', $line);
        self::assertStringNotContainsString($bare, json_encode($line));

        // The user's own card (not an event) still shows it all.
        self::assertSame($id, $c->toPublicArray()['target']['key']);
        self::assertStringContainsString('Private label', $c->summary);
    }

    public function test_with_log_target_key_on_the_view_keeps_the_summary_and_the_sha256(): void
    {
        $c = $this->proposeDelete();
        [$event] = $this->events(WriteProposed::class);

        self::assertSame($c->summary, $event->confirmation->summary);
        self::assertSame($c->payloadSha256(), $event->confirmation->toArray()['payload_sha256']);
        self::assertArrayNotHasKey('payload_hmac', $event->confirmation->toArray());
    }
}
