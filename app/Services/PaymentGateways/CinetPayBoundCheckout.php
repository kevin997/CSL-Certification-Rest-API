<?php

namespace App\Services\PaymentGateways;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use InvalidArgumentException;
use JsonException;

/**
 * An XAF deposit for one Cameroon merchant. Caller resolves tenant and price
 * server-side, durably claims dispatch before start(), stores only sealed
 * data privately and returns only payment_url to the learner. A timed-out
 * POST must not be retried automatically. No platform credential fallback.
 */
final class CinetPayBoundCheckout
{
    public function __construct(
        private readonly CinetPayCollectionClient $client,
        private readonly StringEncrypter $encrypter,
    ) {}

    private function terms(int $spaceId, int $gatewayId, int $orderId, int $transactionId, int $xaf): array
    {
        if (min($spaceId, $gatewayId, $orderId, $transactionId) < 1 || $xaf < 100 || $xaf > 2500000) {
            throw new InvalidArgumentException('Invalid CinetPay order terms.');
        }
        return [
            'contract' => 'cinetpay-cm-xaf:1',
            'space_id' => $spaceId, 'gateway_id' => $gatewayId, 'order_id' => $orderId,
            'transaction_id' => $transactionId, 'amount' => $xaf, 'currency' => 'XAF',
            'merchant_version' => $this->client->credentialVersion(),
        ];
    }

    public function start(
        int $spaceId, int $gatewayId, int $orderId, int $transactionId, int $xaf,
        string $merchantReference, string $description, string $email, string $firstName, string $lastName,
        string $returnUrl, string $cancelUrl, string $notifyUrl, string $language = 'fr',
    ): array {
        $terms = $this->terms($spaceId, $gatewayId, $orderId, $transactionId, $xaf);
        $session = $this->client->initialize($merchantReference, $xaf, $description, $email, $firstName,
            $lastName, $returnUrl, $cancelUrl, $notifyUrl, $language);
        $url = $session['payment_url'];
        unset($session['payment_url']);
        return [
            'payment_url' => $url,
            'sealed' => $this->encrypter->encryptString(json_encode(['terms' => $terms, 'session' => $session], JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Revalidate local immutable terms under order lock at settlement. Successful
     * status is for this exact authenticated checkout; price source is the sealed
     * initiation, not a claim from the webhook or an independent settlement total.
     * Deduplicate on the unique provider reference before fulfilling.
     */
    public function verifiedReceipt(
        int $spaceId, int $gatewayId, int $orderId, int $transactionId, int $xaf, string $merchantReference,
        #[\SensitiveParameter] string $sealed, #[\SensitiveParameter] array $notification,
    ): ?array {
        $terms = $this->terms($spaceId, $gatewayId, $orderId, $transactionId, $xaf);
        try {
            $record = json_decode($this->encrypter->decryptString($sealed), true, 32, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }
        if (!is_array($record) || ($record['terms'] ?? null) !== $terms ||
            !is_array($record['session'] ?? null) ||
            ($record['session']['merchant_transaction_id'] ?? null) !== $merchantReference ||
            !$this->client->confirmsPayment($record['session'], $notification, $xaf)) {
            return null;
        }
        return [
            'provider' => 'cinetpay', 'space_id' => $spaceId, 'gateway_id' => $gatewayId,
            'order_id' => $orderId, 'transaction_id' => $transactionId,
            'merchant_reference' => $merchantReference,
            'provider_reference' => $record['session']['transaction_id'],
            'amount' => $xaf, 'currency' => 'XAF', 'amount_source' => 'authenticated_checkout_initiation',
        ];
    }
}
