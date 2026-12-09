<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Execution\Redactor;
use PHPUnit\Framework\TestCase;

final class RedactorTest extends TestCase
{
    private function redactor(): Redactor
    {
        return new Redactor(['password', 'remember_token', 'api_token', 'token', 'access_token', 'secret', 'client_secret', 'two_factor_recovery_codes']);
    }

    public function test_key_spellings_are_normalised(): void
    {
        $keys = ['apiKey', 'api_key', 'API-KEY', 'x-api-key', 'X_Api_Key', 'accessToken', 'access_token', 'refreshToken', 'csrf_token', 'Authorization', 'authorization_header',
            'secret_key', 'client_secret', 'private_key', 'privateKey', 'password_hash', 'passwordConfirmation', 'passwd', 'cardNumber', 'card_number', 'otp', 'OTP', 'pin', 'cvv', 'cvc', 'remember_token', 'token'];

        foreach ($keys as $key) {
            self::assertSame('[redacted]', $this->redactor()->redact([$key => 'sensitive'])[$key], $key);
        }
    }

    public function test_innocent_keys_are_kept(): void
    {
        $data = ['id' => 1, 'name' => 'x', 'tokens_count' => 5, 'input_tokens' => 10, 'maxTokens' => 3, 'pinned' => true, 'topic' => 't', 'status' => 'open', 'total' => 9.5, 'expires_at' => 'tomorrow', 'turnkey' => 'y', 'spinning' => 1];

        self::assertSame($data, $this->redactor()->redact($data));
    }

    public function test_nested_and_list_structures(): void
    {
        $out = $this->redactor()->redact([
            'user' => ['name' => 'a', 'apiKey' => 'k', 'profile' => ['Secret_Key' => 's', 'bio' => 'ok']],
            'items' => [['id' => 1, 'accessToken' => 't'], ['id' => 2, 'password_hash' => 'h']],
        ]);

        self::assertSame('[redacted]', $out['user']['apiKey']);
        self::assertSame('[redacted]', $out['user']['profile']['Secret_Key']);
        self::assertSame('ok', $out['user']['profile']['bio']);
        self::assertSame('[redacted]', $out['items'][0]['accessToken']);
        self::assertSame('[redacted]', $out['items'][1]['password_hash']);
        self::assertSame(2, $out['items'][1]['id']);
    }

    public function test_bearer_and_jwt_values_are_masked_under_any_key(): void
    {
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dummysignature';
        $out = $this->redactor()->redact([
            'header' => 'Bearer abcdef123456789',
            'note' => 'sent Authorization: bearer abcdefghij.klmno',
            'blob' => $jwt,
            'text' => 'prefix '.$jwt.' suffix',
            'fine' => 'the bearer of this news',
            'short' => 'Bearer x',
        ]);

        self::assertSame('[redacted]', $out['header']);
        self::assertSame('[redacted]', $out['note']);
        self::assertSame('[redacted]', $out['blob']);
        self::assertSame('[redacted]', $out['text']);
        self::assertSame('the bearer of this news', $out['fine']);
        self::assertSame('Bearer x', $out['short']);
    }

    public function test_json_embedded_in_a_string_is_redacted_inside(): void
    {
        $out = $this->redactor()->redact([
            'payload' => '{"user":"a","apiKey":"k","nested":{"password":"p"},"list":[{"token":"t","ok":1}]}',
            'padded' => '  [{"secret":"s","id":2}]',
            'not_json' => '{broken',
            'scalar_json' => '123',
            'text' => 'plain text',
        ]);

        self::assertSame('{"user":"a","apiKey":"[redacted]","nested":{"password":"[redacted]"},"list":[{"token":"[redacted]","ok":1}]}', $out['payload']);
        self::assertSame('[{"secret":"[redacted]","id":2}]', $out['padded']);
        self::assertSame('{broken', $out['not_json']);
        self::assertSame('123', $out['scalar_json']);
        self::assertSame('plain text', $out['text']);

        // Doubly encoded JSON is handled too.
        $inner = json_encode(['apiKey' => 'k']);
        $double = json_encode(['x' => $inner]);
        self::assertStringNotContainsString('"k"', $this->redactor()->redact(['d' => $double])['d']);
    }

    public function test_configured_keys_are_matched_in_normalised_form_and_depth_is_bounded(): void
    {
        $r = new Redactor(['Social Security-Number']);

        self::assertSame('[redacted]', $r->redact(['social_security_number' => '1'])['social_security_number']);

        $deep = 'leaf';
        for ($i = 0; $i < 200; $i++) {
            $deep = [$deep];
        }
        self::assertStringNotContainsString('leaf', json_encode($r->redact($deep)));
    }

    public function test_credential_names_rule(): void
    {
        foreach (['token', 'key', 'apikey', 'api_key', 'apiToken', 'accessToken', 'signature', 'expires', 'auth', 'Authorization', 'password', 'guard', 'secret', 'secret_key'] as $name) {
            self::assertTrue(Redactor::isCredentialName($name), $name);
        }
        foreach (['status', 'page', 'q', 'since', 'order', 'sort', 'monkey_count', 'tokens_count'] as $name) {
            self::assertFalse(Redactor::isCredentialName($name), $name);
        }
    }

    public function test_scalars_pass_through(): void
    {
        self::assertSame([1, 1.5, true, null, 'x'], $this->redactor()->redact([1, 1.5, true, null, 'x']));
        self::assertNull($this->redactor()->redact(null));
    }
}
