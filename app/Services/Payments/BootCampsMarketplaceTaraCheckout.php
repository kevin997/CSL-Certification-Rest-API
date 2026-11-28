<?php

namespace App\Services\Payments;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class BootCampsMarketplaceTaraCheckout
{
    private const BASE = 'https://www.dklo.co/api/tara';

    private const TABLE = 'marketplace_collection_attempts';

    public function __construct(private readonly BootCampsMarketplaceCollection $boundary) {}

    /**
     * For an authenticated internal caller only. amountMinor is an exact whole
     * FCFA amount from an immutable Marketplace order, not a browser quote.
     *
     * @return array<string, mixed>
     */
    public function start(string $attemptId, int $amountMinor, string $currency): array
    {
        $unavailable = $this->outcome('unavailable', $attemptId);
        if (! $this->validId($attemptId) || $currency !== 'XAF' || $amountMinor < 1 || $amountMinor > 2_147_483_647) {
            return $unavailable;
        }

        $gateway = $this->boundary->sandboxGateway();
        $returnUrl = config('payments.marketplace.return_url');
        $webhookUrl = config('payments.marketplace.webhook_url');
        if (! $gateway || ! $this->httpsHost($returnUrl) || ! $this->httpsHost($webhookUrl)
            || ! config('payments.marketplace.tara_checkout_hosts')) {
            return $unavailable;
        }

        $merchant = $gateway->settings['test_business_id'];
        if (strlen($merchant) > 191) {
            return $unavailable;
        }
        $reference = 'kursa-marketplace-'.$attemptId;

        // Claim before the external POST. A retry after an ambiguous timeout
        // checks the existing attempt instead of asking Tara to create twice.
        $claimed = DB::table(self::TABLE)->insertOrIgnore([
            'id' => $attemptId, 'gateway_id' => $gateway->getKey(),
            'amount_minor' => $amountMinor, 'currency' => $currency,
            'merchant_id' => $merchant, 'provider_reference' => $reference,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = $this->find($attemptId);
        if (! $row) {
            return $unavailable;
        }
        if ((int) $row->amount_minor !== $amountMinor || $row->currency !== $currency
            || (int) $row->gateway_id !== (int) $gateway->getKey() || $row->merchant_id !== $merchant) {
            return $this->outcome('conflict', $attemptId);
        }
        if (! $claimed) {
            return $this->storedResult($row, true);
        }

        $response = $this->tara('paymentlinks', [
            'apiKey' => $gateway->settings['test_api_key'],
            'businessId' => $merchant,
            'productId' => $reference,
            'productPrice' => $amountMinor,
            'productName' => 'KURSA Marketplace',
            'productDescription' => 'KURSA Marketplace order',
            'returnUrl' => $returnUrl,
            'webHookUrl' => $webhookUrl,
        ]);

        $url = $response['generalLink'] ?? null;
        if ($this->success($response) && $this->isAllowedCheckoutUrl($url)) {
            DB::table(self::TABLE)->where('id', $attemptId)->update(['payment_url' => $url, 'updated_at' => now()]);
        }

        return $this->storedResult($this->find($attemptId) ?? $row, true);
    }

    /** @return array<string, mixed> */
    public function readback(string $attemptId): array
    {
        $gateway = $this->validId($attemptId) ? $this->boundary->sandboxGateway() : null;
        $row = $gateway ? $this->find($attemptId) : null;
        if (! $row || (int) $row->gateway_id !== (int) $gateway->getKey()
            || $row->merchant_id !== $gateway->settings['test_business_id']) {
            return $this->outcome('unavailable', $attemptId);
        }
        if ($row->provider_payment_id) {
            return $this->storedResult($row);
        }

        $response = $this->tara('transactions/status', [
            'apiKey' => $gateway->settings['test_api_key'],
            'businessId' => $row->merchant_id,
            'productId' => $row->provider_reference,
        ]);
        $payload = $response['payload'] ?? null;
        $payment = is_string($payload) ? json_decode($payload, true) : $payload;
        if (! $this->success($response) || ! is_array($payment) || ! $this->success($payment)) {
            return $this->storedResult($row);
        }

        $amount = $payment['amount'] ?? null;
        $paidAmount = is_int($amount) ? $amount : (is_string($amount) && preg_match('/\A[1-9][0-9]{0,9}\z/', $amount) ? (int) $amount : null);
        $paymentId = $payment['paymentId'] ?? null;
        if (! is_string($paymentId) || trim($paymentId) === '' || strlen($paymentId) > 191
            || ! $this->boundary->matchesCapturedReceipt([
                'attempt_id' => $row->id, 'gateway_id' => (int) $row->gateway_id,
                'merchant_id' => $row->merchant_id, 'provider_reference' => $row->provider_reference,
                'amount_minor' => (int) $row->amount_minor, 'currency' => $row->currency,
            ], [
                'status' => 'captured',
                'attempt_id' => $row->id, 'gateway_id' => (int) $gateway->getKey(),
                'merchant_id' => $payment['businessId'] ?? null, 'provider_reference' => $payment['productId'] ?? null,
                'amount_minor' => $paidAmount, 'currency' => $payment['currency'] ?? null,
            ])) {
            return $this->storedResult($row);
        }

        try {
            DB::table(self::TABLE)->where('id', $attemptId)->whereNull('provider_payment_id')->update([
                'provider_payment_id' => $paymentId, 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // A provider payment ID cannot fund multiple attempts.
            return $this->storedResult($row);
        }

        return $this->storedResult($this->find($attemptId) ?? $row);
    }

    /** @return array<string, mixed> */
    private function tara(string $path, array $data): array
    {
        try {
            $response = Http::acceptJson()->asJson()->connectTimeout(5)->timeout(15)
                ->withOptions(['allow_redirects' => false])
                ->post(self::BASE.'/'.$path, $data);
            $payload = $response->successful() ? $response->json() : null;

            return is_array($payload) ? $payload : [];
        } catch (ConnectionException) {
            return [];
        }
    }

    private function success(array $response): bool
    {
        return is_string($response['status'] ?? null) && strtoupper($response['status']) === 'SUCCESS';
    }

    private function validId(string $id): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $id) === 1;
    }

    private function find(string $id): ?object
    {
        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    /** @return array<string, mixed> */
    private function storedResult(object $row, bool $includeUrl = false): array
    {
        $data = ['amount_minor' => (int) $row->amount_minor, 'currency' => $row->currency];
        if ($row->provider_payment_id) {
            return $this->outcome('verified', $row->id) + $data + ['provider_payment_id' => $row->provider_payment_id];
        }
        if ($includeUrl && $this->isAllowedCheckoutUrl($row->payment_url)) {
            return $this->outcome('ready', $row->id) + $data + ['payment_url' => $row->payment_url];
        }

        return $this->outcome('pending', $row->id) + $data;
    }

    /** @return array{status: string, attempt_id: string} */
    private function outcome(string $status, string $attemptId): array
    {
        return ['status' => $status, 'attempt_id' => $attemptId];
    }

    private function isAllowedCheckoutUrl(mixed $url): bool
    {
        $host = $this->httpsHost($url);

        return $host !== null && in_array($host, config('payments.marketplace.tara_checkout_hosts', []), true);
    }

    private function httpsHost(mixed $url): ?string
    {
        if (! is_string($url) || strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return null;
        }

        return strtolower($parts['host'] ?? '');
    }
}
