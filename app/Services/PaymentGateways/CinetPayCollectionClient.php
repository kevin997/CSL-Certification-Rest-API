<?php

namespace App\Services\PaymentGateways;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use InvalidArgumentException;
use RuntimeException;

/** One tenant's Cameroon XAF hosted collections. No transfers, refunds or shared token cache. */
final class CinetPayCollectionClient
{
    private readonly string $api;
    private readonly string $checkoutHost;

    public function __construct(
        private readonly Factory $http,
        #[\SensitiveParameter] private readonly string $apiKey,
        #[\SensitiveParameter] private readonly string $apiPassword,
        bool $live,
    ) {
        if ($apiPassword === '' || !str_starts_with($apiKey, $live ? 'sk_live_' : 'sk_test_')) {
            throw new InvalidArgumentException('Invalid CinetPay credential or mode.');
        }
        $this->api = $live ? 'https://api.cinetpay.co' : 'https://api.cinetpay.net';
        $this->checkoutHost = $live ? 'secure.cinetpay.co' : 'secure.cinetpay.net';
    }

    /** For the sealed server-side binding only. A rotated account must not verify an older checkout. */
    public function credentialVersion(): string
    {
        return hash('sha256', json_encode([$this->api, $this->apiKey, $this->apiPassword], JSON_THROW_ON_ERROR));
    }

    private function request(): PendingRequest
    {
        return $this->http->asJson()->acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(12);
    }

    private function authenticated(): PendingRequest
    {
        $response = $this->request()->post($this->api.'/v1/oauth/login', ['api_key' => $this->apiKey, 'api_password' => $this->apiPassword]);
        $token = $response->json('access_token');
        if (!$response->successful() || !is_string($token) || trim($token) === '') {
            throw new RuntimeException('CinetPay authentication unavailable.');
        }
        return $this->request()->withToken($token);
    }

    /** URLs must be generated server-side for the correct space. Save the secrets server-side, expose only payment_url. */
    public function initialize(string $reference, int $xaf, string $description, string $email, string $firstName, string $lastName, string $returnUrl, string $cancelUrl, string $notifyUrl, string $language = 'fr'): array
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{1,30}\z/D', $reference) || $xaf < 100 || $xaf > 2500000 || !in_array($language, ['en', 'fr'], true)
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || trim($description) === '' || mb_strlen(trim($firstName)) < 2 || mb_strlen(trim($lastName)) < 2
            || max(mb_strlen($firstName), mb_strlen($lastName), mb_strlen($description)) > 255) {
            throw new InvalidArgumentException('Invalid CinetPay checkout data.');
        }
        foreach ([$returnUrl, $cancelUrl, $notifyUrl] as $url) {
            if (strlen($url) > 120 || !$this->validHttpsUrl($url)) {
                throw new InvalidArgumentException('Invalid CinetPay callback URL.');
            }
        }
        $response = $this->authenticated()->post($this->api.'/v1/payment', [
            'merchant_transaction_id' => $reference, 'amount' => $xaf, 'currency' => 'XAF', 'designation' => $description,
            'client_email' => $email, 'client_first_name' => $firstName, 'client_last_name' => $lastName, 'lang' => $language,
            'success_url' => $returnUrl, 'failed_url' => $cancelUrl, 'notify_url' => $notifyUrl, 'channel' => 'PUSH',
        ]);
        $data = $response->json();
        if (!$response->successful() || !is_array($data) || ($data['merchant_transaction_id'] ?? null) !== $reference) {
            throw new RuntimeException('CinetPay checkout response unavailable.');
        }
        foreach (['transaction_id','payment_token','notify_token','payment_url'] as $field) {
            if (!is_string($data[$field] ?? null) || trim($data[$field]) === '') {
                throw new RuntimeException('Incomplete CinetPay checkout response.');
            }
        }
        if (!$this->validHttpsUrl($data['payment_url']) || parse_url($data['payment_url'], PHP_URL_HOST) !== $this->checkoutHost) {
            throw new RuntimeException('Unexpected CinetPay checkout origin.');
        }
        return array_intersect_key($data, array_flip(['transaction_id','merchant_transaction_id','payment_token','notify_token','payment_url']));
    }

    private function validHttpsUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_PASS) === null && parse_url($url, PHP_URL_PORT) === null
            && !str_contains($url, '\\');
    }

    /** $session must be the immutable stored result of initialize() for this exact order, tenant and amount. */
    public function confirmsPayment(array $session, array $notification, ?int $expectedXaf = null): bool
    {
        foreach (['transaction_id','merchant_transaction_id','notify_token'] as $field) {
            if (!is_string($session[$field] ?? null) || $session[$field] === '' || !is_string($notification[$field] ?? null)
                || !hash_equals($session[$field], $notification[$field])) {
                return false;
            }
        }
        if (!is_string($session['payment_token'] ?? null) || $session['payment_token'] === '') {
            return false;
        }
        $response = $this->authenticated()->get($this->api.'/v1/payment/'.rawurlencode($session['payment_token']));
        // The v1 status contract does not guarantee these fields. Never ignore a
        // contradictory amount or currency if the provider does supply one.
        $body = $response->json();
        if (!is_array($body) || ($expectedXaf !== null && (
            (array_key_exists('amount', $body) && !in_array($body['amount'], [$expectedXaf, (string) $expectedXaf], true)) ||
            (array_key_exists('currency', $body) && $body['currency'] !== 'XAF')
        ))) {
            return false;
        }
        return $response->successful() && in_array($response->json('code'), [100, '100'], true) && $response->json('status') === 'SUCCESS'
            && $response->json('merchant_transaction_id') === $session['merchant_transaction_id']
            && $response->json('transaction_id') === $session['transaction_id'];
    }
}
