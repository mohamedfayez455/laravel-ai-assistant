<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Destructive;

use Illuminate\Auth\GenericUser;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationView;
use MohamedFayez\AiAssistant\Confirmation\DestructiveIntent;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Confirmation\PendingConfirmation;
use MohamedFayez\AiAssistant\Confirmation\WriteSummary;
use MohamedFayez\AiAssistant\Execution\Exceptions\InvalidArguments;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Execution\SubRequestFactory;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use PHPUnit\Framework\TestCase;

/**
 * ADR 0015 §4: the destructive record (v2 with kind, target and ability bound), the summary, the refusal statuses and the
 * body-less DELETE sub-request. Write records stay v1, byte for byte.
 */
final class DestructiveRecordTest extends TestCase
{
    private const MODEL = 'Fixtures\\GatewayShop\\Models\\Address';

    private function destructiveTool(): ToolDefinition
    {
        return new ToolDefinition('address_delete', 'address.delete', 'Delete one of your saved addresses. DESTRUCTIVE.', [
            'type' => 'object', 'properties' => ['address' => ['type' => 'integer']], 'required' => ['address'], 'additionalProperties' => false,
        ], [
            'method' => 'DELETE', 'uri' => 'shop/addresses/{address}', 'route_name' => 'shop.addresses.destroy', 'action' => 'A@destroy',
            'path_params' => ['address'], 'query_params' => [], 'body_params' => [], 'auth_guards' => ['web'],
            'soft_delete' => ['model' => self::MODEL, 'param' => 'address'],
        ], [
            'source' => 'developer_modified', 'fields' => ['destructive_signoff'], 'forced' => false,
            'destructive_signoff' => ['reason' => 'Users archive their own addresses.', 'evidence_digest' => 'sha256:'.str_repeat('0', 64), 'tests' => true, 'model' => self::MODEL],
        ], 'destructive', true);
    }

    private function writeTool(): ToolDefinition
    {
        return new ToolDefinition('order_update', 'order.update', 'Update.', ['type' => 'object', 'properties' => ['order' => ['type' => 'integer'], 'note' => ['type' => 'string']], 'required' => ['order'], 'additionalProperties' => false], [
            'method' => 'PATCH', 'uri' => 'orders/{order}', 'route_name' => null, 'action' => 'A@update',
            'path_params' => ['order'], 'query_params' => [], 'body_params' => ['note'], 'auth_guards' => [],
        ], ['source' => 'developer_modified', 'fields' => ['write_signoff'], 'forced' => false, 'write_signoff' => ['reason' => 'x', 'evidence_digest' => 'sha256:'.str_repeat('0', 64), 'tests' => false]], 'write', true);
    }

    private function deletion(string $state = PendingConfirmation::PENDING): PendingConfirmation
    {
        $tool = $this->destructiveTool();
        $summary = WriteSummary::destructive($tool, 'shop/addresses/42');

        return new PendingConfirmation(
            str_repeat('b', 32), 'address_delete', 'address.delete', $tool->hash(), 'mh', 'DELETE', 'shop/addresses/42', ['address' => 42],
            ['class' => 'App\\User', 'id' => '7'], 'web', null, 'http://shop.test', 'chat-1',
            $summary['title'], $summary['summary'], $summary['fields'], 1_800_000_000, 1_800_000_300, $state,
            null, null, null, null, false, null, null,
            PendingConfirmation::KIND_DESTRUCTIVE, ['model' => self::MODEL, 'param' => 'address', 'key' => '42'], 'ai-assistant.destructive',
        );
    }

    private function write(): PendingConfirmation
    {
        $tool = $this->writeTool();
        $summary = WriteSummary::build($tool, 'orders/42', ['order' => 42, 'note' => 'x']);

        return new PendingConfirmation(
            str_repeat('a', 32), 'order_update', 'order.update', $tool->hash(), 'mh', 'PATCH', 'orders/42', ['order' => 42, 'note' => 'x'],
            ['class' => 'App\\User', 'id' => '7'], 'web', null, 'http://shop.test', null, $summary['title'], $summary['summary'], $summary['fields'], 1_800_000_000, 1_800_000_600,
        );
    }

    public function test_the_summary_and_title_are_built_by_the_package(): void
    {
        $summary = WriteSummary::destructive($this->destructiveTool(), 'shop/addresses/42');

        self::assertSame('Delete address', $summary['title']);
        self::assertSame('DELETE shop/addresses/42 — archive Address', $summary['summary']);
        self::assertSame([], $summary['fields']);
    }

    public function test_a_camel_case_model_makes_a_readable_title(): void
    {
        $tool = $this->destructiveTool();
        $tool->binding['soft_delete']['model'] = 'App\\Models\\OrderItem';

        self::assertSame('Delete order item', WriteSummary::destructive($tool, 'x/1')['title']);
    }

    public function test_a_write_record_stays_v1_without_any_destructive_key(): void
    {
        $record = $this->write()->toRecord();

        self::assertSame(1, $record['v']);
        foreach (['kind', 'target', 'ability'] as $key) {
            self::assertArrayNotHasKey($key, $record);
        }
        self::assertSame(PendingConfirmation::KIND_WRITE, PendingConfirmation::fromRecord($record)->kind);
        self::assertArrayNotHasKey('kind', $this->write()->toPublicArray());
        self::assertSame(['id', 'state', 'tool', 'title', 'summary', 'method', 'path', 'payload', 'fields', 'created_at', 'expires_at'], array_keys($this->write()->toPublicArray()));
        self::assertArrayNotHasKey('kind', $this->write()->toView()->toArray());
    }

    public function test_a_destructive_record_is_v2_and_round_trips_with_its_binding(): void
    {
        $record = $this->deletion()->toRecord();

        self::assertSame(2, $record['v']);
        self::assertSame('destructive', $record['kind']);
        self::assertSame(['model' => self::MODEL, 'param' => 'address', 'key' => '42'], $record['target']);
        self::assertSame('ai-assistant.destructive', $record['ability']);

        $back = PendingConfirmation::fromRecord(json_decode((string) json_encode($record), true));
        self::assertTrue($back->isDestructive());
        self::assertSame($record['target'], $back->target);
        self::assertSame('ai-assistant.destructive', $back->ability);
    }

    public function test_the_record_versions_cannot_be_mixed(): void
    {
        $v2 = $this->deletion()->toRecord();
        $v1 = $this->write()->toRecord();

        // v1 with a kind, v2 without one, v2 with a broken target: none is a record.
        self::assertNull(PendingConfirmation::fromRecord($v1 + ['kind' => 'destructive']));
        self::assertNull(PendingConfirmation::fromRecord($v1 + ['target' => ['model' => 'M', 'param' => 'p', 'key' => '1']]));
        $noKind = $v2;
        unset($noKind['kind']);
        self::assertNull(PendingConfirmation::fromRecord($noKind));
        self::assertNull(PendingConfirmation::fromRecord(['kind' => 'write'] + $v2));
        foreach ([null, 'x', ['model' => 'M', 'param' => 'p'], ['model' => '', 'param' => 'p', 'key' => '1'], ['model' => 'M', 'param' => 'p', 'key' => 1]] as $target) {
            $bad = $v2;
            $bad['target'] = $target;
            self::assertNull(PendingConfirmation::fromRecord($bad), json_encode($target));
        }
        $future = $v2;
        $future['v'] = 3;
        self::assertNull(PendingConfirmation::fromRecord($future));
    }

    public function test_the_public_shape_of_a_deletion(): void
    {
        $public = $this->deletion()->toPublicArray(true);

        self::assertSame('destructive', $public['kind']);
        self::assertTrue($public['requires_password_confirmation']);
        self::assertTrue($public['password_confirmed']);
        self::assertSame(['model' => 'Address', 'param' => 'address', 'key' => '42'], $public['target']);
        self::assertSame('DELETE', $public['method']);
        self::assertFalse($this->deletion()->toPublicArray()['password_confirmed']);
        // Only a pending confirmation can be "fresh".
        self::assertFalse($this->deletion(PendingConfirmation::COMPLETED)->toPublicArray(true)['password_confirmed']);
    }

    public function test_the_audit_view_carries_the_target_and_can_drop_the_key(): void
    {
        $view = $this->deletion()->toView();

        self::assertInstanceOf(ConfirmationView::class, $view);
        self::assertSame('destructive', $view->toArray()['kind']);
        self::assertSame(['model' => self::MODEL, 'param' => 'address', 'key' => '42'], $view->toArray()['target']);
        self::assertNull($this->deletion()->toView(false)->toArray()['target']['key']);
    }

    public function test_the_new_refusals_have_their_http_codes_and_details(): void
    {
        $codes = [
            'destructive_disabled' => 503, 'destructive_forbidden' => 403, 'password_confirmation_unavailable' => 403,
            'password_confirmation_required' => 423, 'too_many_destructive' => 429,
        ];

        foreach ($codes as $status => $code) {
            $e = new ConfirmationRefused($status);
            self::assertSame($code, $e->httpStatus(), $status);
            self::assertSame([], $e->details);
            self::assertNotSame('The confirmation was refused.', $e->getMessage(), $status);
        }

        self::assertSame('Password confirmation required.', (new ConfirmationRefused('password_confirmation_required'))->getMessage());
        self::assertSame(['a' => 1], (new ConfirmationRefused('password_confirmation_required', '', ['a' => 1]))->details);
    }

    public function test_the_intent_is_read_only(): void
    {
        $intent = new DestructiveIntent('t', 's', 'M', 'p', null);

        self::assertSame('t', $intent->tool);
        self::assertNull($intent->key);
        self::assertTrue(isset($intent->slug));
        self::assertFalse(isset($intent->key));

        foreach (['tool', 'extra'] as $name) {
            try {
                $intent->{$name} = 'x';
                self::fail('writing must throw');
            } catch (\LogicException) {
                self::assertSame('t', $intent->tool);
            }
        }

        $this->expectException(\LogicException::class);
        $intent->nothing;
    }

    // --------------------------------------------------- the DELETE request

    public function test_the_delete_sub_request_is_a_real_delete_without_a_body(): void
    {
        $factory = new SubRequestFactory;
        $ctx = GuardAuthContext::for(new GenericUser(['id' => 1]));

        $request = $factory->makeWrite($this->destructiveTool(), ['address' => 42], $ctx, null, 'http://shop.test', true, 'idem-1');

        self::assertSame('DELETE', $request->getMethod());
        self::assertSame('/shop/addresses/42', $request->getPathInfo());
        self::assertSame('', $request->getContent());
        self::assertFalse($request->headers->has('Content-Type'));
        self::assertSame([], $request->request->all());
        self::assertSame('', $request->getQueryString() ?? '');
        self::assertSame('idem-1', $request->headers->get('Idempotency-Key'));
        self::assertSame('XMLHttpRequest', $request->headers->get('X-Requested-With'));
        self::assertNull($request->query->get('_method'));
    }

    public function test_only_a_destructive_tool_can_be_sent_as_a_delete(): void
    {
        $tool = $this->writeTool();
        $tool->binding['method'] = 'DELETE';
        $ctx = GuardAuthContext::for(new GenericUser(['id' => 1]));

        $this->expectException(InvalidArguments::class);
        (new SubRequestFactory)->makeWrite($tool, ['order' => 1], $ctx, null, 'http://shop.test', true, 'k');
    }

    public function test_a_destructive_tool_is_never_sent_as_anything_but_a_delete(): void
    {
        $tool = $this->destructiveTool();
        $tool->binding['method'] = 'POST';
        $ctx = GuardAuthContext::for(new GenericUser(['id' => 1]));

        $this->expectException(InvalidArguments::class);
        (new SubRequestFactory)->makeWrite($tool, ['address' => 1], $ctx, null, 'http://shop.test', true, 'k');
    }
}
