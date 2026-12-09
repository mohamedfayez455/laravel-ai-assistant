<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use Illuminate\Http\JsonResponse;
use MohamedFayez\AiAssistant\Execution\Redactor;
use MohamedFayez\AiAssistant\Execution\ResponseInterpreter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ResponseInterpreterTest extends TestCase
{
    private function interpret(Response $response, int $max = 32768)
    {
        return (new ResponseInterpreter(new Redactor(['secret', 'password']), $max))->interpret($response);
    }

    public function test_json_success_is_decoded_and_redacted(): void
    {
        $result = $this->interpret(new JsonResponse(['a' => 1, 'secret' => 'x', 'n' => ['Password' => 'y']]));

        self::assertTrue($result->ok);
        self::assertSame(['a' => 1, 'secret' => '[redacted]', 'n' => ['Password' => '[redacted]']], $result->data);
    }

    public function test_json_content_types_and_empty_bodies(): void
    {
        foreach (['application/json', 'application/json; charset=utf-8', 'application/vnd.api+json', 'application/problem+json'] as $type) {
            $result = $this->interpret(new Response('{"a":1}', 200, ['Content-Type' => $type]));
            self::assertTrue($result->ok, $type);
        }

        self::assertNull($this->interpret(new Response('', 204, ['Content-Type' => 'application/json']))->data);
    }

    public function test_non_json_and_special_responses_are_unsupported_and_not_read(): void
    {
        self::assertSame('unsupported_response', $this->interpret(new Response('<h1>x</h1>', 200, ['Content-Type' => 'text/html']))->status);
        self::assertSame('unsupported_response', $this->interpret(new Response('{"a":1}', 200, ['Content-Type' => 'text/plain']))->status);
        self::assertSame('unsupported_response', $this->interpret(new Response('not json', 200, ['Content-Type' => 'application/json']))->status);

        $read = false;
        $streamed = new StreamedResponse(function () use (&$read): void {
            $read = true;
        });
        self::assertSame('unsupported_response', $this->interpret($streamed)->status);
        self::assertFalse($read);
        self::assertSame('unsupported_response', $this->interpret(new BinaryFileResponse(__FILE__))->status);
    }

    public function test_redirects_are_reported(): void
    {
        foreach ([301, 302, 303, 307] as $code) {
            $result = $this->interpret(new RedirectResponse('http://x/login', $code));
            self::assertSame('redirect', $result->status);
            self::assertStringNotContainsString('login', (string) $result->message);
        }
    }

    public function test_error_statuses_map_and_messages_are_capped(): void
    {
        $map = [401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found', 429 => 'rate_limited', 422 => 'validation_error'];

        foreach ($map as $code => $status) {
            $result = $this->interpret(new JsonResponse(['message' => str_repeat('é', 300)."\n"], $code));
            self::assertSame($status, $result->status);
            self::assertFalse($result->ok);
            self::assertSame($code, $result->httpStatus);
            self::assertSame(200, mb_strlen((string) $result->message));
        }

        self::assertNull($this->interpret(new Response('<html>', 403))->message);
    }

    public function test_unprocessable_responses_carry_redacted_errors(): void
    {
        $result = $this->interpret(new JsonResponse(['message' => 'bad', 'errors' => ['q' => ['x'], 'password' => ['y']]], 422));

        self::assertSame(['q' => ['x'], 'password' => ['[redacted]']], $result->errors);
    }

    public function test_validation_errors_are_capped(): void
    {
        $errors = [];
        for ($i = 0; $i < 40; $i++) {
            $errors['field'.$i] = [str_repeat('é', 500), 'two', 'three', 'four', 'five'];
        }
        $errors['password'] = ['p'];

        $result = $this->interpret(new JsonResponse(['message' => 'bad', 'errors' => $errors], 422));

        self::assertCount(20, $result->errors);
        foreach ($result->errors as $messages) {
            self::assertLessThanOrEqual(3, count($messages));
            foreach ($messages as $message) {
                self::assertLessThanOrEqual(200, mb_strlen($message));
            }
        }
        self::assertSame(200, mb_strlen($result->errors['field0'][0]));
        self::assertSame(['two', 'three'], array_slice($result->errors['field0'], 1));

        $tiny = $this->interpret(new JsonResponse(['errors' => $errors], 422), 300);
        self::assertLessThanOrEqual(300, strlen((string) json_encode($tiny->errors, JSON_UNESCAPED_UNICODE)));

        $odd = $this->interpret(new JsonResponse(['errors' => ['a' => 'single', 'b' => [['nested' => 1], 'ok'], 'c' => 5]], 422));
        self::assertSame(['a' => ['single'], 'b' => ['ok'], 'c' => []], $odd->errors);
    }

    public function test_bodies_far_above_the_cap_are_refused_without_decoding(): void
    {
        $body = '{"a":"'.str_repeat('x', 900).'"}';

        self::assertSame('response_too_large', $this->interpret(new Response($body, 200, ['Content-Type' => 'application/json']), 100)->status);
        self::assertTrue($this->interpret(new Response($body, 200, ['Content-Type' => 'application/json']), 200)->truncated);
        // Not even valid JSON: refused for size first, never parsed.
        self::assertSame('response_too_large', $this->interpret(new Response(str_repeat('{', 5000), 200, ['Content-Type' => 'application/json']), 100)->status);
    }

    public function test_5xx_and_other_statuses_never_forward_the_body(): void
    {
        foreach ([500, 502, 503, 400, 405, 409, 419] as $code) {
            $result = $this->interpret(new JsonResponse(['message' => 'trace /var/www/x.php', 'exception' => 'Boom'], $code));

            self::assertSame('server_error', $result->status, (string) $code);
            self::assertNull($result->message);
            self::assertNull($result->data);
            self::assertNull($result->errors);
            self::assertSame($code, $result->httpStatus);
        }
    }

    public function test_size_cap_truncates_on_a_character_boundary(): void
    {
        $result = $this->interpret(new JsonResponse(['t' => str_repeat('é', 200)]), 201);

        self::assertTrue($result->truncated);
        self::assertLessThanOrEqual(201, strlen($result->data));
        self::assertTrue(mb_check_encoding($result->data, 'UTF-8'));
        self::assertGreaterThan(201, $result->meta['response_bytes']);

        $exact = $this->interpret(new JsonResponse(['a' => 1]), 7);
        self::assertFalse($exact->truncated);
        self::assertSame(['a' => 1], $exact->data);
    }

    public function test_model_facing_array_hides_internals(): void
    {
        $array = $this->interpret(new JsonResponse(['a' => 1]))->toArray();

        self::assertSame(['ok' => true, 'status' => 'ok', 'http_status' => 200, 'data' => ['a' => 1]], $array);
        self::assertArrayNotHasKey('meta', $array);
    }
}
