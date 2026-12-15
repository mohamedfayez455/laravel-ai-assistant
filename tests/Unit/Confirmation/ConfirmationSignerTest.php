<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Confirmation;

use MohamedFayez\AiAssistant\Confirmation\ConfirmationSigner;
use PHPUnit\Framework\TestCase;

final class ConfirmationSignerTest extends TestCase
{
    private const KEY = 'base64:c2VjcmV0LXNlY3JldC1zZWNyZXQtc2VjcmV0LTEyMzQ=';

    /**
     * @return array<string, mixed>
     */
    private function record(): array
    {
        return ['v' => 1, 'id' => str_repeat('a', 32), 'payload' => ['note' => 'Leave at door', 'order' => 42], 'result' => ['data' => new \stdClass], 'tenant' => null];
    }

    public function test_a_sealed_record_verifies_after_a_json_round_trip(): void
    {
        $signer = new ConfirmationSigner(self::KEY);
        $sealed = $signer->seal($this->record());

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $sealed['mac']);
        // `{}` decodes to `[]`: the MAC must not depend on it.
        self::assertTrue($signer->verify(json_decode((string) json_encode($sealed), true)));
    }

    public function test_any_change_to_a_field_breaks_the_mac(): void
    {
        $signer = new ConfirmationSigner(self::KEY);
        $sealed = json_decode((string) json_encode($signer->seal($this->record())), true);

        foreach ([
            static function (array $r): array {
                $r['payload']['note'] = 'Leave with neighbour';

                return $r;
            },
            static function (array $r): array {
                $r['payload']['extra'] = 1;

                return $r;
            },
            static function (array $r): array {
                $r['id'] = str_repeat('b', 32);

                return $r;
            },
            static function (array $r): array {
                $r['tenant'] = 'acme';

                return $r;
            },
            static function (array $r): array {
                unset($r['mac']);

                return $r;
            },
            static function (array $r): array {
                $r['mac'] = str_repeat('0', 64);

                return $r;
            },
        ] as $i => $tamper) {
            self::assertFalse($signer->verify($tamper($sealed)), 'tamper #'.$i);
        }
    }

    public function test_a_record_sealed_with_another_key_does_not_verify_and_key_order_is_irrelevant(): void
    {
        $sealed = json_decode((string) json_encode((new ConfirmationSigner(self::KEY))->seal($this->record())), true);

        self::assertFalse((new ConfirmationSigner('base64:b3RoZXI='))->verify($sealed));

        $reordered = array_reverse($sealed, true);
        self::assertTrue((new ConfirmationSigner(self::KEY))->verify($reordered));
    }

    public function test_without_a_key_nothing_verifies(): void
    {
        foreach ([null, '', '  '] as $key) {
            $signer = new ConfirmationSigner($key);
            self::assertFalse($signer->available());
            self::assertFalse($signer->verify(['mac' => str_repeat('0', 64)]));
        }
    }

    public function test_the_record_key_and_the_audit_key_are_different_sub_keys_of_the_app_key(): void
    {
        $signer = new ConfirmationSigner(self::KEY);
        $payload = '{"note":"x"}';

        self::assertSame(hash_hmac('sha256', $payload, hash_hmac('sha256', 'laravel-ai-assistant/confirmations/audit/v1', self::KEY, true)), $signer->payloadHmac($payload));
        self::assertNotSame($signer->payloadHmac($payload), hash_hmac('sha256', $payload, hash_hmac('sha256', 'laravel-ai-assistant/confirmations/v1', self::KEY, true)));
        self::assertNotSame($signer->payloadHmac($payload), hash_hmac('sha256', $payload, self::KEY), 'never the raw app key');
        self::assertNotSame($signer->payloadHmac($payload), (new ConfirmationSigner('base64:b3RoZXI='))->payloadHmac($payload));
    }
}
