<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Confirmation;

use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Confirmation\PendingConfirmation;
use MohamedFayez\AiAssistant\Confirmation\WriteSummary;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use PHPUnit\Framework\TestCase;

final class PendingConfirmationTest extends TestCase
{
    private function tool(): ToolDefinition
    {
        return new ToolDefinition('order_update', 'order.update', 'Update one of your orders.', [
            'type' => 'object',
            'properties' => ['order' => ['type' => 'integer'], 'note' => ['type' => 'string', 'description' => 'A note for the courier.'], 'status' => ['type' => 'string']],
            'required' => ['order'],
            'additionalProperties' => false,
        ], [
            'method' => 'PATCH', 'uri' => 'orders/{order}', 'route_name' => 'orders.update', 'action' => 'A@update',
            'path_params' => ['order'], 'query_params' => [], 'body_params' => ['note', 'status'], 'auth_guards' => [],
        ], ['source' => 'developer_modified', 'fields' => ['write_signoff'], 'forced' => false, 'write_signoff' => ['reason' => 'x', 'evidence_digest' => 'sha256:'.str_repeat('0', 64), 'tests' => false]], 'write', true);
    }

    private function confirmation(): PendingConfirmation
    {
        $payload = ['order' => 42, 'note' => 'Leave at door'];
        $summary = WriteSummary::build($this->tool(), 'orders/42', $payload);

        return new PendingConfirmation(
            str_repeat('a', 32), 'order_update', 'order.update', $this->tool()->hash(), 'mh', 'PATCH', 'orders/42', $payload,
            ['class' => 'App\\User', 'id' => '7'], 'web', null, 'http://shop.test', 'chat-1',
            $summary['title'], $summary['summary'], $summary['fields'], 1_800_000_000, 1_800_000_600,
        );
    }

    public function test_the_summary_is_built_from_the_binding_and_field_names_not_values(): void
    {
        $summary = WriteSummary::build($this->tool(), 'orders/42', ['order' => 42, 'note' => 'Leave at door']);

        self::assertSame('Order update', $summary['title']);
        self::assertSame('PATCH orders/42 — note', $summary['summary']);
        self::assertSame([['name' => 'note', 'value' => 'Leave at door', 'description' => 'A note for the courier.']], $summary['fields']);
        self::assertSame('PATCH orders/42', WriteSummary::build($this->tool(), 'orders/42', ['order' => 42])['summary']);
        self::assertSame('Add note', WriteSummary::title('add_note'));
        self::assertSame('Shop write create', WriteSummary::title('shop_write.create'));
    }

    public function test_the_public_shape_is_the_documented_one(): void
    {
        $public = $this->confirmation()->toPublicArray();

        self::assertSame(['id', 'state', 'tool', 'title', 'summary', 'method', 'path', 'payload', 'fields', 'created_at', 'expires_at'], array_keys($public));
        self::assertSame('pending', $public['state']);
        self::assertSame('2027-01-15T08:00:00Z', $public['created_at']);
        self::assertSame('2027-01-15T08:10:00Z', $public['expires_at']);
        self::assertSame(['order' => 42, 'note' => 'Leave at door'], $public['payload']);

        $done = $this->confirmation()->with(['state' => 'completed', 'performed' => 'yes', 'result' => ['ok' => true, 'status' => 'executed']])->toPublicArray();
        self::assertSame('yes', $done['performed']);
        self::assertSame(['ok' => true, 'status' => 'executed'], $done['result']);

        // The private binding never leaks into the public shape.
        foreach (['user', 'guard', 'tenant', 'origin', 'tool_hash', 'mac', 'chat_id'] as $key) {
            self::assertArrayNotHasKey($key, $public);
        }
        self::assertInstanceOf(\stdClass::class, $this->confirmation()->with(['payload' => []])->toPublicArray()['payload']);
    }

    public function test_a_record_round_trips_and_is_strictly_parsed(): void
    {
        $c = $this->confirmation()->with(['state' => 'completed', 'claimedAt' => 1_800_000_100, 'finishedAt' => 1_800_000_101, 'performed' => 'unknown', 'result' => ['ok' => false]]);
        $record = json_decode((string) json_encode($c->toRecord()), true);

        self::assertEquals($c, PendingConfirmation::fromRecord($record));
        self::assertSame($c->payloadSha256(), $record['payload_sha256']);

        foreach ([
            'version' => ['v' => 2],
            'state' => ['state' => 'bogus'],
            'performed' => ['performed' => 'maybe'],
            'user' => ['user' => ['class' => 'A']],
            'expires' => ['expires_at' => '1800000600'],
            'tenant missing' => ['tenant' => 5],
            'payload swapped' => ['payload' => ['order' => 43, 'note' => 'Leave at door']],
            'fields' => ['fields' => [['name' => 'note']]],
        ] as $label => $change) {
            self::assertNull(PendingConfirmation::fromRecord($change + $record), $label);
        }

        $missing = $record;
        unset($missing['tool_hash']);
        self::assertNull(PendingConfirmation::fromRecord($missing));
    }

    public function test_the_canonical_payload_sorts_keys_and_keeps_an_empty_payload_an_object(): void
    {
        $a = $this->confirmation()->with(['payload' => ['order' => 42, 'note' => 'x']]);
        $b = $this->confirmation()->with(['payload' => ['note' => 'x', 'order' => 42]]);

        self::assertSame($a->canonicalPayload(), $b->canonicalPayload());
        self::assertSame('{"note":"x","order":42}', $a->canonicalPayload());
        self::assertSame('{}', $this->confirmation()->with(['payload' => []])->canonicalPayload());
    }

    public function test_with_rejects_unknown_properties_and_does_not_mutate(): void
    {
        $c = $this->confirmation();
        $copy = $c->with(['state' => 'cancelled']);

        self::assertSame('pending', $c->state);
        self::assertSame('cancelled', $copy->state);
        self::assertTrue($copy->isTerminal());
        self::assertFalse($c->isTerminal());

        $this->expectException(\InvalidArgumentException::class);
        $c->with(['nope' => 1]);
    }

    public function test_refusals_map_to_the_documented_http_statuses_with_safe_messages(): void
    {
        foreach ([
            'not_found' => 404, 'in_progress' => 409, 'outcome_unknown' => 409, 'cancelled' => 409, 'invalidated' => 409, 'context_changed' => 409,
            'recursive' => 409, 'expired' => 410, 'payload_not_accepted' => 422, 'writes_disabled' => 503, 'store_unavailable' => 503,
            'header_required' => 400, 'too_many_pending' => 429, 'invalid_arguments' => 422, 'payload_too_large' => 422, 'confirmation_required' => 409,
        ] as $status => $http) {
            $e = new ConfirmationRefused($status);
            self::assertSame($http, $e->httpStatus(), $status);
            self::assertSame($status, $e->status);
            self::assertNotSame('', $e->getMessage());
        }

        self::assertSame('Not found.', (new ConfirmationRefused('not_found'))->getMessage());
        self::assertSame('Custom.', (new ConfirmationRefused('invalid_arguments', 'Custom.'))->getMessage());
        self::assertSame(409, (new ConfirmationRefused('something_new'))->httpStatus());
    }
}
