<?php

declare(strict_types=1);

namespace App\Services\PaymentGateways;

use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use RuntimeException;

final class CamPayCollectionClient
{
    private readonly string $origin;

    public function __construct(private readonly Factory $http, private readonly string $token, string $mode)
    {
        $this->origin = match ($mode) {
            'sandbox' => 'https://demo.campay.net',
            'live' => 'https://www.campay.net',
            default => throw new InvalidArgumentException('Invalid CamPay mode.'),
        };
        if ($token === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new InvalidArgumentException('Invalid CamPay access token.');
        }
    }

    private function request()
    {
        return $this->http->acceptJson()->asJson()->withToken($this->token, 'Token')
            ->connectTimeout(3)->timeout(10)->withOptions(['allow_redirects' => false]);
    }

    private function validate(string $order, int $xaf): void
    {
        if (! preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $order) || $xaf < 1) {
            throw new InvalidArgumentException('Invalid CamPay collection terms.');
        }
    }

    private function uuid(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $id) === 1;
    }

    /** Caller claims the order once before initiating. Never retry an ambiguous collection automatically. */
    public function initiate(string $order, int $xaf, string $phone): string
    {
        $this->validate($order, $xaf);
        if (! preg_match('/\A2376[0-9]{8}\z/', $phone)) {
            throw new InvalidArgumentException('Use a Cameroon mobile number with country code.');
        }
        $response = $this->request()->post($this->origin.'/api/collect/', [
            'external_reference' => $order, 'amount' => (string) $xaf, 'from' => $phone,
            'currency' => 'XAF', 'description' => 'KURSA order '.$order,
        ]);
        $id = $response->json('reference');
        if (! $response->successful() || ! $this->uuid($id)) {
            throw new RuntimeException('CamPay initiation unconfirmed. Reconcile before retrying.');
        }

        return $id;
    }

    /** Caller supplies a server-generated return URL, never a shopper's redirect parameter. */
    public function createHostedLink(string $order, int $xaf, string $returnUrl): array
    {
        $this->validate($order, $xaf);
        if (! filter_var($returnUrl, FILTER_VALIDATE_URL) || parse_url($returnUrl, PHP_URL_SCHEME) !== 'https'
            || parse_url($returnUrl, PHP_URL_USER) !== null || parse_url($returnUrl, PHP_URL_PASS) !== null) {
            throw new InvalidArgumentException('Invalid CamPay return address.');
        }
        $response = $this->request()->post($this->origin.'/api/get_payment_link/', [
            'amount' => (string) $xaf, 'currency' => 'XAF', 'external_reference' => $order,
            'description' => 'KURSA order '.$order, 'redirect_url' => $returnUrl,
            'failure_redirect_url' => $returnUrl, 'payment_options' => 'MOMO', 'payer_can_pay_more' => 'no',
        ]);
        $id = $response->json('reference');
        $url = $response->json('link');
        $hosts = $this->origin === 'https://demo.campay.net' ? ['demo.campay.net'] : ['campay.net', 'www.campay.net'];
        if ($response->status() !== 200 || ! $this->uuid($id)) {
            throw new RuntimeException('CamPay payment link unconfirmed. Reconcile before retrying.');
        }
        if (! is_string($url)
            || ! filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[[:cntrl:][:space:]\\\\\\\\]/', $url)
            || parse_url($url, PHP_URL_SCHEME) !== 'https' || ! in_array(parse_url($url, PHP_URL_HOST), $hosts, true)
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
            || parse_url($url, PHP_URL_PORT) !== null || parse_url($url, PHP_URL_FRAGMENT) !== null) {
            $url = null; // Preserve the authenticated reference for reconciliation, never an unsafe redirect.
        }

        return ['reference' => $id, 'link' => $url];
    }

    /** Relies only on a fresh authenticated receipt, never on the callback contents. */
    public function isPaid(string $id, string $order, int $xaf): bool
    {
        return $this->verifiedStatus($id, $order, $xaf) === 'SUCCESSFUL';
    }

    public function verifiedStatus(string $id, string $order, int $xaf): string
    {
        $this->validate($order, $xaf);
        if (! $this->uuid($id)) {
            throw new InvalidArgumentException('Invalid CamPay transaction reference.');
        }
        $result = $this->request()->get($this->origin.'/api/transaction/'.$id.'/');
        $receipt = $result->json();
        if (! $result->successful() || ! is_array($receipt)) {
            throw new RuntimeException('CamPay verification unavailable.');
        }
        $amount = $receipt['amount'] ?? null;
        if (! in_array($receipt['status'] ?? null, ['SUCCESSFUL', 'FAILED', 'PENDING'], true) || ($receipt['currency'] ?? null) !== 'XAF'
            || ($receipt['reference'] ?? null) !== $id || ($receipt['external_reference'] ?? null) !== $order
            || (! is_int($amount) && ! is_string($amount))
            || ! preg_match('/\A'.preg_quote((string) $xaf, '/').'(?:\.0+)?\z/', (string) $amount)) {
            throw new RuntimeException('CamPay receipt does not match the expected collection.');
        }

        return $receipt['status'];
    }
}
