<?php

declare(strict_types=1);

namespace App\Services\PaymentGateways;

use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use RuntimeException;

/** Flutterwave v3 Standard hosted collections; does not fulfill orders. */
final class FlutterwaveCollectionClient
{
    private const API = 'https://api.flutterwave.com/v3';

    public function __construct(private Factory $http, #[\SensitiveParameter] private string $secret, string $mode)
    {
        $prefix = match ($mode) {
            'test' => 'FLWSECK_TEST-',
            'live' => 'FLWSECK-',
            default => throw new InvalidArgumentException('Invalid Flutterwave mode.'),
        };
        if (!str_starts_with($secret, $prefix) || strlen($secret) <= strlen($prefix) || preg_match('/\s/', $secret)) {
            throw new InvalidArgumentException('Flutterwave secret does not match mode.');
        }
    }

    public function initialize(string $reference, int $amountXaf, string $email, string $returnUrl): string
    {
        $this->validateExpected($reference, $amountXaf);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !filter_var($returnUrl, FILTER_VALIDATE_URL)
            || parse_url($returnUrl, PHP_URL_SCHEME) !== 'https' || parse_url($returnUrl, PHP_URL_USER) !== null) {
            throw new InvalidArgumentException('Invalid Flutterwave checkout details.');
        }
        $response = $this->request()->post(self::API.'/payments', [
            'tx_ref' => $reference, 'amount' => $amountXaf, 'currency' => 'XAF',
            'redirect_url' => $returnUrl, 'payment_options' => 'mobilemoneyxaf',
            'customer' => ['email' => $email],
        ]);
        $link = $response->json('data.link');
        if (!$response->successful() || $response->json('status') !== 'success'
            || !is_string($link) || !preg_match('~\Ahttps://checkout\.flutterwave\.com/v3/hosted/pay/[A-Za-z0-9_-]+\z~', $link)) {
            throw new RuntimeException('Flutterwave checkout did not return a trusted link.');
        }

        return $link;
    }

    public function verifiedPayment(string $providerId, string $reference, int $amountXaf): bool
    {
        $this->validateExpected($reference, $amountXaf);
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $providerId)) {
            return false;
        }
        $response = $this->request()->get(self::API.'/transactions/'.$providerId.'/verify');
        $data = $response->json('data');
        if (!$response->successful() || $response->json('status') !== 'success' || !is_array($data)) {
            return false;
        }

        return ($data['status'] ?? null) === 'successful'
            && ($data['tx_ref'] ?? null) === $reference
            && ($data['currency'] ?? null) === 'XAF'
            && (is_int($data['id'] ?? null) || is_string($data['id'] ?? null))
            && (string) $data['id'] === $providerId
            && in_array($data['amount'] ?? null, [$amountXaf, (string) $amountXaf], true);
    }

    /** Recover the durable sale reference when no webhook or hosted URL arrived. GET only. */
    public function paidIdByReference(string $reference, int $amountXaf): ?string
    {
        $this->validateExpected($reference, $amountXaf);
        $response = $this->request()->get(self::API.'/transactions/verify_by_reference', ['tx_ref' => $reference]);
        $data = $response->json('data');
        if (!$response->successful() || $response->json('status') !== 'success' || !is_array($data)
            || ($data['status'] ?? null) !== 'successful' || ($data['currency'] ?? null) !== 'XAF'
            || ($data['tx_ref'] ?? null) !== $reference || !in_array($data['amount'] ?? null, [$amountXaf, (string)$amountXaf], true)
            || (!is_int($data['id'] ?? null) && !is_string($data['id'] ?? null)) || !preg_match('/^[1-9][0-9]{0,19}$/D', (string)$data['id'])) {
            return null;
        }
        return (string)$data['id'];
    }

    private function request(): \Illuminate\Http\Client\PendingRequest
    {
        return $this->http->acceptJson()->withToken($this->secret)->withoutRedirecting()->connectTimeout(4)->timeout(10);
    }

    private function validateExpected(string $reference, int $amountXaf): void
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $reference) || $amountXaf <= 0 || $amountXaf > 2147483647) {
            throw new InvalidArgumentException('Invalid Flutterwave reference or XAF amount.');
        }
    }
}
