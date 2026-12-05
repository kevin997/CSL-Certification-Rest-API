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

    /** Relies only on a fresh authenticated receipt, never on the callback contents. */
    public function isPaid(string $id, string $order, int $xaf): bool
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
        if (in_array($receipt['status'] ?? null, ['FAILED', 'PENDING'], true)) {
            return false;
        }
        $amount = $receipt['amount'] ?? null;
        if (($receipt['status'] ?? null) !== 'SUCCESSFUL' || ($receipt['currency'] ?? null) !== 'XAF'
            || ($receipt['reference'] ?? null) !== $id || ($receipt['external_reference'] ?? null) !== $order
            || (! is_int($amount) && ! is_string($amount))
            || ! preg_match('/\A'.preg_quote((string) $xaf, '/').'(?:\.0+)?\z/', (string) $amount)) {
            throw new RuntimeException('CamPay receipt does not match the expected collection.');
        }
        return true;
    }
}
