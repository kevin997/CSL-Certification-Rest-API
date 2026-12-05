<?php

namespace App\Services\PaymentGateways;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

final class PaystackNigeriaClient
{
    private const HOST = 'https://api.paystack.co';

    public function __construct(private readonly string $apiKey, private readonly string $mode)
    {
        $prefix = match ($mode) {
            'sandbox' => 'sk_test_',
            'live' => 'sk_live_',
            default => throw new InvalidArgumentException('Invalid Paystack mode.'),
        };
        if (! str_starts_with($this->apiKey, $prefix)) {
            throw new InvalidArgumentException('Paystack credential does not match the requested mode.');
        }
    }

    public static function kobo(string $amount): int
    {
        if (! preg_match('/^([0-9]{1,12})(?:\.([0-9]{1,2}))?$/D', $amount, $match)) {
            throw new InvalidArgumentException('Invalid NGN amount.');
        }

        $value = (int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0');
        if ($value < 5000) {
            throw new InvalidArgumentException('Charge is below the Paystack NGN minimum.');
        }

        return $value;
    }

    /** Persist the reference and claim creation once before calling. This method never retries a POST. */
    public function initialize(string $reference, string $amount, string $email): string
    {
        $this->assertReference($reference);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid customer email.');
        }

        $response = Http::withToken($this->apiKey)->acceptJson()->timeout(8)
            ->withOptions(['allow_redirects' => false])->post(self::HOST.'/transaction/initialize', [
                'reference' => $reference,
                'currency' => 'NGN',
                'amount' => (string) self::kobo($amount),
                'email' => $email,
            ]);
        $payload = $response->json();
        $url = $payload['data']['authorization_url'] ?? null;
        if (! $response->successful() || ($payload['status'] ?? null) !== true
            || ($payload['data']['reference'] ?? null) !== $reference
            || ! is_string($url) || ! preg_match('~^https://checkout\.paystack\.com/[A-Za-z0-9_-]+$~D', $url)) {
            throw new RuntimeException('Paystack initiation could not be confirmed; reconcile the existing reference.');
        }

        return $url;
    }

    /** Never grant access from a browser redirect or from the top-level API status alone. */
    public function succeeded(string $reference, string $expectedAmount): bool
    {
        $this->assertReference($reference);
        $response = Http::withToken($this->apiKey)->acceptJson()->timeout(8)
            ->withOptions(['allow_redirects' => false])->get(self::HOST.'/transaction/verify/'.rawurlencode($reference));
        if (! $response->successful()) {
            return false;
        }

        $payload = $response->json();
        $result = $payload['data'] ?? [];
        return ($payload['status'] ?? null) === true
            && ($result['status'] ?? null) === 'success'
            && ($result['reference'] ?? null) === $reference
            && ($result['currency'] ?? null) === 'NGN'
            && ($result['domain'] ?? null) === ($this->mode === 'live' ? 'live' : 'test')
            && ($result['amount'] ?? null) === self::kobo($expectedAmount);
    }

    /** Current Paystack-Signature header: a timestamp and one or more rotating-key signatures. */
    public static function validSignature(string $rawBody, string $header, array $secrets, int $now): bool
    {
        if (strlen($header) > 4096) {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $field) {
            $field = trim($field);
            if (str_starts_with($field, 't=')) {
                if ($timestamp !== null || ! preg_match('/^t=([0-9]{1,12})$/D', $field, $match)) {
                    return false;
                }
                $timestamp = $match[1];
            } elseif (preg_match('/^v1=(whk_[A-Za-z0-9_]+):([a-f0-9]{128})$/D', $field, $match)) {
                $signatures[] = [$match[1], $match[2]];
            }
        }

        if ($timestamp === null || abs($now - (int) $timestamp) > 300) {
            return false;
        }

        foreach ($signatures as [$keyId, $signature]) {
            $secret = $secrets[$keyId] ?? null;
            if (is_string($secret) && str_starts_with($secret, 'whsec_')
                && hash_equals(hash_hmac('sha512', $timestamp.'.'.$rawBody, $secret), $signature)) {
                return true;
            }
        }

        return false;
    }

    private function assertReference(string $reference): void
    {
        if (! preg_match('/^[A-Za-z0-9.=-]{8,80}$/D', $reference)) {
            throw new InvalidArgumentException('Invalid Paystack reference.');
        }
    }
}
