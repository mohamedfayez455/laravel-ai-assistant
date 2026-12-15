<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MohamedFayez\AiAssistant\Execution\Exceptions\InvalidArguments;
use MohamedFayez\AiAssistant\Execution\ExecutionScope;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Execution\Redactor;
use MohamedFayez\AiAssistant\Execution\ResponseInterpreter;
use MohamedFayez\AiAssistant\Execution\SubRequestFactory;
use MohamedFayez\AiAssistant\Execution\ToolResult;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The pure pieces of write execution (ADR 0013 §5): the sub-request of a write, the response table with
 * `performed`, the stored-result round trip and the chat flag of ExecutionScope.
 */
final class WriteExecutionTest extends TestCase
{
    /**
     * @param  list<string>  $body
     */
    private function tool(string $method = 'PATCH', array $body = ['note', 'status'], string $uri = 'orders/{order}'): ToolDefinition
    {
        $schema = ['type' => 'object', 'properties' => ['order' => ['type' => 'integer'], 'note' => ['type' => 'string'], 'status' => ['type' => 'string']], 'required' => ['order'], 'additionalProperties' => false];

        return new ToolDefinition('order_update', 'order.update', 'd', $schema, [
            'method' => $method, 'uri' => $uri, 'route_name' => null, 'action' => 'A@b',
            'path_params' => ['order'], 'query_params' => [], 'body_params' => $body, 'auth_guards' => [],
        ], ['source' => 'developer_modified', 'fields' => ['write_signoff'], 'forced' => false, 'write_signoff' => ['reason' => 'r', 'evidence_digest' => 'd', 'tests' => false]], 'write', true);
    }

    private function ctx(array $headers = []): GuardAuthContext
    {
        return GuardAuthContext::for(new GenericUser(['id' => 1]), null, $headers);
    }

    private function interpret(Response $response, int $max = 32768): ToolResult
    {
        return (new ResponseInterpreter(new Redactor(['secret', 'password']), $max))->interpretWrite($response);
    }

    // ------------------------------------------------------------ makeWrite

    public function test_the_write_request_has_the_bound_method_a_json_body_of_schema_keys_and_the_key_header(): void
    {
        $request = (new SubRequestFactory)->makeWrite($this->tool(), ['order' => 42, 'note' => 'Leave at door', 'status' => 'x y'], $this->ctx(), null, 'http://app.test', true, str_repeat('a', 32));

        self::assertSame('PATCH', $request->getMethod());
        self::assertSame('http://app.test/orders/42', $request->getUri());
        self::assertSame('application/json', $request->headers->get('Content-Type'));
        self::assertSame(str_repeat('a', 32), $request->headers->get('Idempotency-Key'));
        self::assertSame('XMLHttpRequest', $request->headers->get('X-Requested-With'));
        self::assertSame('application/json', $request->headers->get('Accept'));
        self::assertSame(['note' => 'Leave at door', 'status' => 'x y'], json_decode($request->getContent(), true));
        self::assertSame(['note' => 'Leave at door', 'status' => 'x y'], $request->json()->all());
        self::assertSame([], $request->query->all());
        self::assertNull($request->input('_method'));
    }

    public function test_only_schema_body_keys_reach_the_body_and_the_path_value_is_not_repeated(): void
    {
        $request = (new SubRequestFactory)->makeWrite($this->tool('POST', ['note']), ['order' => 42, 'note' => 'a', 'is_admin' => true, '_method' => 'DELETE', '_token' => 'x', 'status' => 'extra'], $this->ctx(), null, 'http://app.test', true, 'k');

        self::assertSame('POST', $request->getMethod());
        self::assertSame(['note' => 'a'], json_decode($request->getContent(), true));
    }

    public function test_an_empty_body_is_an_empty_json_object_and_types_are_kept(): void
    {
        $factory = new SubRequestFactory;
        self::assertSame('{}', $factory->makeWrite($this->tool('PUT', []), ['order' => 1], $this->ctx(), null, 'http://app.test', true, 'k')->getContent());

        $typed = $factory->makeWrite($this->tool('POST', ['a', 'b', 'c']), ['order' => 1, 'a' => true, 'b' => 7.5, 'c' => 3], $this->ctx(), null, 'http://app.test', true, 'k');
        self::assertSame('{"a":true,"b":7.5,"c":3}', $typed->getContent());
    }

    public function test_a_method_override_cannot_be_declared_by_a_body_param_or_a_non_write_method(): void
    {
        $factory = new SubRequestFactory;

        try {
            $factory->makeWrite($this->tool('POST', ['_method']), ['order' => 1, '_method' => 'DELETE'], $this->ctx(), null, 'http://app.test', true, 'k');
            self::fail('A _-prefixed body param must be refused.');
        } catch (InvalidArguments) {
            self::assertTrue(true);
        }

        foreach (['GET', 'DELETE', 'HEAD'] as $method) {
            try {
                $factory->makeWrite($this->tool($method, []), ['order' => 1], $this->ctx(), null, 'http://app.test', true, 'k');
                self::fail($method.' is not a write method');
            } catch (InvalidArguments) {
                self::assertTrue(true);
            }
        }
    }

    public function test_csrf_idempotency_and_method_headers_cannot_be_set_by_config_or_context(): void
    {
        $hostile = ['X-CSRF-TOKEN' => 'forged', 'X-XSRF-TOKEN' => 'forged', 'Idempotency-Key' => 'forged', 'X-HTTP-Method-Override' => 'DELETE', 'Content-Type' => 'text/plain', 'X-Custom' => 'fine'];
        $outer = Request::create('http://app.test/outer', 'POST', [], [], [], ['HTTP_X_CSRF_TOKEN' => 'outer', 'HTTP_IDEMPOTENCY_KEY' => 'outer', 'HTTP_AUTHORIZATION' => 'Bearer t']);
        $factory = new SubRequestFactory(['Authorization', 'X-CSRF-TOKEN', 'X-XSRF-TOKEN', 'Idempotency-Key']);

        $request = $factory->makeWrite($this->tool(), ['order' => 1], $this->ctx($hostile), $outer, 'http://app.test', true, 'real-key');

        self::assertNull($request->headers->get('X-CSRF-TOKEN'));
        self::assertNull($request->headers->get('X-XSRF-TOKEN'));
        self::assertNull($request->headers->get('X-HTTP-Method-Override'));
        self::assertSame('real-key', $request->headers->get('Idempotency-Key'));
        self::assertSame('application/json', $request->headers->get('Content-Type'));
        self::assertSame('Bearer t', $request->headers->get('Authorization'));
        self::assertSame('fine', $request->headers->get('X-Custom'));
        self::assertSame('PATCH', $request->getMethod());
    }

    public function test_the_path_is_built_like_a_reads_and_cannot_be_smuggled(): void
    {
        $request = (new SubRequestFactory)->makeWrite($this->tool('PUT', []), ['order' => '1/2?x=1'], $this->ctx(), null, 'http://app.test', true, 'k');

        self::assertSame('/orders/1%2F2%3Fx%3D1', $request->getRequestUri());
        $this->expectException(InvalidArguments::class);
        (new SubRequestFactory)->makeWrite($this->tool('PUT', []), ['order' => '..'], $this->ctx(), null, 'http://app.test', true, 'k');
    }

    // ----------------------------------------------------------- interpretWrite

    /**
     * @return array<string, array{0: int, 1: ?string, 2: string, 3: bool, 4: string}> status, body, result status, ok, performed
     */
    public static function responses(): array
    {
        $json = '{"id":5}';

        return [
            '200 json' => [200, $json, 'executed', true, 'yes'],
            '201 json' => [201, $json, 'executed', true, 'yes'],
            '202 json' => [202, $json, 'executed', true, 'yes'],
            '204 empty' => [204, '', 'executed', true, 'yes'],
            '200 empty' => [200, '', 'executed', true, 'yes'],
            '200 html' => [200, '<html>', 'executed', true, 'yes'],
            '200 broken json' => [200, '{"id":', 'executed', true, 'yes'],
            '301' => [301, '', 'redirect', false, 'unknown'],
            '302' => [302, '', 'redirect', false, 'unknown'],
            '401' => [401, '{"message":"no"}', 'unauthenticated', false, 'no'],
            '403' => [403, '{"message":"no"}', 'forbidden', false, 'no'],
            '404' => [404, '{}', 'not_found', false, 'no'],
            '409' => [409, '{"message":"clash"}', 'conflict', false, 'no'],
            '419' => [419, '', 'csrf_rejected', false, 'no'],
            '422' => [422, '{"errors":{"a":["bad"]}}', 'validation_error', false, 'no'],
            '429' => [429, '', 'rate_limited', false, 'no'],
            '400 other' => [400, '{}', 'server_error', false, 'unknown'],
            '500' => [500, 'SQLSTATE secret', 'server_error', false, 'unknown'],
            '503' => [503, '', 'server_error', false, 'unknown'],
        ];
    }

    /** @dataProvider responses */
    #[DataProvider('responses')]
    public function test_the_response_table(int $status, string $body, string $expectedStatus, bool $ok, string $performed): void
    {
        $type = str_starts_with($body, '{') ? 'application/json' : 'text/html';
        $result = $this->interpret(new Response($body, $status, ['Content-Type' => $type]));

        self::assertSame($expectedStatus, $result->status);
        self::assertSame($ok, $result->ok);
        self::assertSame($performed, $result->meta['performed']);
        self::assertSame($performed, $result->toArray()['performed']);
        self::assertSame($status, $result->httpStatus);
    }

    public function test_a_successful_write_returns_redacted_capped_data(): void
    {
        $result = $this->interpret(new JsonResponse(['id' => 5, 'password' => 'hunter2', 'secret' => 's']));
        self::assertSame(['id' => 5, 'password' => '[redacted]', 'secret' => '[redacted]'], $result->data);

        $big = $this->interpret(new JsonResponse(['text' => str_repeat('x', 500)]), 100);
        self::assertTrue($big->truncated);
        self::assertTrue($big->ok);
        self::assertSame('yes', $big->meta['performed']);
        self::assertLessThanOrEqual(100, strlen($big->data));

        // Absurdly large: the change happened, the body is just not shown.
        $huge = $this->interpret(new Response(str_repeat('a', 2000), 200, ['Content-Type' => 'application/json']), 100);
        self::assertTrue($huge->ok);
        self::assertNull($huge->data);
        self::assertTrue($huge->truncated);
    }

    public function test_a_write_never_reads_a_5xx_or_non_json_success_body_and_streams_still_count_as_executed(): void
    {
        $five = $this->interpret(new Response('SQLSTATE[23000] password=hunter2', 500));
        self::assertNull($five->message);
        self::assertStringNotContainsString('hunter2', (string) json_encode($five->toArray()));

        $html = $this->interpret(new Response('<p>hello secret</p>', 200, ['Content-Type' => 'text/html']));
        self::assertNull($html->data);
        self::assertSame('executed', $html->status);

        $stream = $this->interpret(new StreamedResponse(static function (): void {}, 200));
        self::assertSame('executed', $stream->status);
        self::assertNull($stream->data);
        self::assertSame('unknown', $this->interpret(new RedirectResponse('/x'))->meta['performed']);
    }

    public function test_a_422_carries_capped_redacted_errors(): void
    {
        $errors = [];
        for ($i = 0; $i < 30; $i++) {
            $errors['f'.$i] = ['one', 'two', 'three', 'four', str_repeat('y', 500)];
        }

        $result = $this->interpret(new JsonResponse(['message' => 'The given data was invalid.', 'errors' => $errors], 422));

        self::assertSame('validation_error', $result->status);
        self::assertSame('The given data was invalid.', $result->message);
        self::assertCount(ResponseInterpreter::MAX_ERROR_FIELDS, $result->errors);
        self::assertCount(ResponseInterpreter::MAX_ERROR_MESSAGES, $result->errors['f0']);
    }

    public function test_reads_are_unchanged_by_the_write_interpreter(): void
    {
        $read = (new ResponseInterpreter(new Redactor([])))->interpret(new JsonResponse(['a' => 1]));

        self::assertSame(['ok' => true, 'status' => 'ok', 'http_status' => 200, 'data' => ['a' => 1]], $read->toArray());
        self::assertArrayNotHasKey('performed', $read->meta);
    }

    // ------------------------------------------------------------- ToolResult

    public function test_a_stored_result_round_trips(): void
    {
        $original = $this->interpret(new JsonResponse(['errors' => ['a' => ['bad']], 'message' => 'm'], 422));
        $copy = ToolResult::fromArray($original->toArray());

        self::assertSame($original->toArray(), $copy->toArray());

        $ok = ToolResult::fromArray($this->interpret(new JsonResponse(['id' => 1], 201))->toArray());
        self::assertTrue($ok->ok);
        self::assertSame(['id' => 1], $ok->data);
        self::assertSame(201, $ok->httpStatus);
        self::assertSame('yes', $ok->meta['performed']);
    }

    // ---------------------------------------------------------- ExecutionScope

    public function test_the_chat_flag_is_separate_from_tool_depth_and_never_negative(): void
    {
        $scope = new ExecutionScope;

        self::assertFalse($scope->chatActive());
        $scope->enterChat();
        $scope->enterChat();
        self::assertTrue($scope->chatActive());
        self::assertFalse($scope->isActive(), 'a chat is not a tool call');
        $scope->leaveChat();
        self::assertTrue($scope->chatActive());
        $scope->leaveChat();
        $scope->leaveChat();
        self::assertFalse($scope->chatActive());

        $scope->enter();
        self::assertFalse($scope->chatActive());
        self::assertTrue($scope->isActive());
    }
}
