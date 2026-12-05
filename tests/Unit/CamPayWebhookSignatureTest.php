<?php

namespace Tests\Unit;

use App\Services\PaymentGateways\CamPayWebhookSignature;
use PHPUnit\Framework\TestCase;

final class CamPayWebhookSignatureTest extends TestCase
{
    private function jwt(array $claims, string $alg = 'HS256'): string
    {
        $encode = static fn (string $v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $input = $encode(json_encode(['alg' => $alg])).'.'.$encode(json_encode($claims));

        return $input.'.'.$encode(hash_hmac('sha256', $input, 'test-secret', true));
    }

    public function test_requires_signature_source_algorithm_and_valid_time(): void
    {
        $valid = $this->jwt(['source' => 'campay', 'exp' => 1002, 'nbf' => 999]);
        self::assertTrue(CamPayWebhookSignature::valid($valid, 'test-secret', 1000));
        self::assertFalse(CamPayWebhookSignature::valid($valid, 'another-space-secret', 1000));
        self::assertFalse(CamPayWebhookSignature::valid($valid, 'test-secret', 1002));
        self::assertFalse(CamPayWebhookSignature::valid($valid, 'test-secret', 998));
        self::assertFalse(CamPayWebhookSignature::valid($this->jwt(['source' => 'unrelated']), 'test-secret', 1000));
        self::assertFalse(CamPayWebhookSignature::valid($this->jwt(['source' => 'campay'], 'none'), 'test-secret', 1000));
        self::assertFalse(CamPayWebhookSignature::valid($this->jwt(['source' => 'campay', 'exp' => null]), 'test-secret', 1000));
    }
}
