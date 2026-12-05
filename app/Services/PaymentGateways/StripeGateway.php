<?php

namespace App\Services\PaymentGateways;

use App\Models\Transaction;
use App\Models\PaymentGatewaySetting;
use Illuminate\Support\Facades\Log;
use App\Services\Subscriptions\StripeTierAmount;

// Using class aliases to avoid conflicts with Stripe SDK
use Stripe\StripeClient as StripeSDK;
use Stripe\Exception\ApiErrorException as StripeApiException;

class StripeGateway implements PaymentGatewayInterface
{
    /**
     * Stripe client
     *
     * @var \Stripe\StripeClient
     */
    protected $stripeClient;
    
    /**
     * Stripe API key
     *
     * @var string
     */
    protected $apiKey;
    
    /**
     * Stripe API version
     *
     * @var string
     */
    protected $apiVersion;
    
    /**
     * Stripe webhook secret
     *
     * @var string
     */
    protected $webhookSecret;
    
    /**
     * Gateway settings
     *
     * @var PaymentGatewaySetting
     */
    protected $settings;
    
    /**
     * Initialize the payment gateway with settings
     *
     * @param PaymentGatewaySetting $settings
     * @return void
     */
    public function initialize(PaymentGatewaySetting $settings): void
{
    $this->settings = $settings;
    
    // Extract API credentials from settings with detailed logging
    $this->apiKey = $settings->getSetting('api_key');
    $this->apiVersion = $settings->getSetting('api_version', '2023-10-16');
    $this->webhookSecret = $settings->getSetting('webhook_secret');
    
    // Check for test mode and use appropriate keys
    $isTestMode = $settings->getSetting('test_mode', false);
    if ($isTestMode) {
        // Try to get test keys if in test mode
        $testApiKey = $settings->getSetting('test_api_key');
        if (!empty($testApiKey)) {
            $this->apiKey = $testApiKey;
            Log::info('[StripeGateway] Using test API key');
        }
    }
    
    // Enhanced logging for Stripe initialization
    Log::info('[StripeGateway] Initializing Stripe client', [
        'gateway_id' => $settings->id,
        'gateway_code' => $settings->code,
        'environment_id' => $settings->environment_id,
        'api_key_present' => !empty($this->apiKey),
        'api_key_length' => $this->apiKey ? strlen($this->apiKey) : 0,
        'api_key_starts_with' => $this->apiKey ? substr($this->apiKey, 0, 3) : 'none',
        'api_version' => $this->apiVersion,
        'webhook_secret_present' => !empty($this->webhookSecret),
        'test_mode' => $isTestMode,
        'settings_type' => is_array($settings->settings) ? 'array' : (is_string($settings->settings) ? 'string' : gettype($settings->settings)),
    ]);
    
    // Check if API key is available before initializing
    if (empty($this->apiKey)) {
        Log::error('[StripeGateway] Missing API key', [
            'gateway_id' => $settings->id,
            'gateway_code' => $settings->code,
            'environment_id' => $settings->environment_id
        ]);
        throw new \Exception('Stripe API key is missing. Please check your payment gateway settings.');
    }
    
    // Initialize the Stripe client
    $this->stripeClient = new StripeSDK([
        'api_key' => $this->apiKey,
        'stripe_version' => $this->apiVersion
    ]);
    
    // Verify the API key works by making a simple API call
    try {
        $this->stripeClient->balance->retrieve();
        Log::info('[StripeGateway] API key verification successful');
    } catch (\Exception $e) {
        Log::error('[StripeGateway] API key verification failed', ['error' => $e->getMessage()]);
        // We don't throw here to allow the payment flow to continue and fail gracefully if needed
    }
}

    /**
     * Create a payment session/intent
     * 
     * This method creates a Stripe PaymentIntent and returns the client_secret
     * for use with Stripe Elements on the frontend
     *
     * @param Transaction $transaction
     * @param array $paymentData
     * @return array
     */
    public function createPayment(Transaction $transaction, array $paymentData = []): array
    {
        try {
            // Log before attempting to create payment intent
            Log::info('[StripeGateway] Attempting to create payment intent', [
                'transaction_id' => $transaction->id,
                'order_id' => $transaction->order_id,
                'amount' => $transaction->total_amount,
                'currency' => $transaction->currency,
                'api_key_present' => !empty($this->apiKey),
                'api_key_starts_with' => $this->apiKey ? substr($this->apiKey, 0, 3) : 'none',
                'stripe_client_initialized' => isset($this->stripeClient),
                'gateway_id' => $this->settings->id ?? null,
                'gateway_code' => $this->settings->code ?? null
            ]);
            
            // Check if Stripe client is initialized
            if (!isset($this->stripeClient)) {
                Log::error('[StripeGateway] Stripe client not initialized');
                return [
                    'success' => false,
                    'message' => 'Stripe client not initialized. Please check payment gateway settings.'
                ];
            }
            
            $isTier = $transaction->order?->hasSubscriptionTier() === true;
            $gatewayAmount = $isTier
                ? \App\Services\Subscriptions\StripeTierAmount::fromMajorUnits((string) $transaction->total_amount, (string) $transaction->currency)
                : (int) round($transaction->total_amount * 100);
            
            // Prepare payment intent parameters
            $paymentIntentParams = [
                'amount' => $gatewayAmount,
                'currency' => strtolower($transaction->currency),
                'payment_method_types' => ['card'],
                'metadata' => [
                    'transaction_id' => $transaction->id,
                    'order_id' => $transaction->order_id,
                    'environment_id' => $transaction->environment_id ?? null
                ],
                'description' => $transaction->description ?? "Payment for order #{$transaction->order_id}",
            ];
            
            // Only include customer email in metadata and receipt_email if it's valid
            if (!empty($transaction->customer_email) && filter_var($transaction->customer_email, FILTER_VALIDATE_EMAIL)) {
                $paymentIntentParams['metadata']['customer_email'] = $transaction->customer_email;
                $paymentIntentParams['receipt_email'] = $transaction->customer_email;
                
                Log::info('[StripeGateway] Including customer email', [
                    'email' => $transaction->customer_email
                ]);
            } else {
                Log::info('[StripeGateway] No valid customer email found', [
                    'raw_email' => $transaction->customer_email ?? 'null'
                ]);
            }
            
            // Create a PaymentIntent with proper error handling
            $paymentIntent = $isTier
                ? $this->stripeClient->paymentIntents->create($paymentIntentParams, [
                    'idempotency_key' => 'kursa-tier-v1-'.$transaction->transaction_id,
                ])
                : $this->stripeClient->paymentIntents->create($paymentIntentParams);
            
            // Update transaction with payment intent ID
            $transaction->gateway_transaction_id = $paymentIntent->id;
            $transaction->payment_gateway_setting_id = $this->settings->id;
            $transaction->gateway_response = json_encode($paymentIntent);
            $transaction->save();
            
            Log::info('[StripeGateway] Payment intent created successfully', [
                'payment_intent_id' => $paymentIntent->id,
                'transaction_id' => $transaction->id,
                'order_id' => $transaction->order_id
            ]);
            
            // Return the client_secret for Stripe Elements
            return [
                'success' => true,
                'type' => 'client_secret',
                'value' => $paymentIntent->client_secret,
                'client_secret' => $paymentIntent->client_secret,
                'payment_intent_id' => $paymentIntent->id,
                'publishable_key' => $this->settings->getSetting('publishable_key')
            ];
        } catch (\Exception $e) {
            Log::error('[StripeGateway] Error creating payment intent', [
                'error' => $e->getMessage(),
                'error_type' => get_class($e),
                'transaction_id' => $transaction->id,
                'api_key_present' => !empty($this->apiKey),
                'stripe_client_initialized' => isset($this->stripeClient),
                'trace' => $e->getTraceAsString()
            ]);
            
            return [
                'success' => false,
                'message' => 'Failed to create payment: ' . $e->getMessage()
            ];
        }
    }
    
    /**
     * Process a payment
     *
     * @param Transaction $transaction
     * @param array $paymentData
     * @return array
     */
    public function processPayment(Transaction $transaction, array $paymentData = []): array
    {
        // Only Stripe.js confirms the PaymentIntent created by createPayment.
        // A browser-supplied reference or card is not a receipt.
        return $this->unverified();
    }

    public function verifyPayment(string $transactionId): array
    {
        if (!preg_match('/^pi_[A-Za-z0-9]{1,128}$/D', $transactionId) || !$this->settings?->getKey() || !$this->stripeClient) {
            return $this->unverified();
        }

        try {
            // The interface passes only a provider reference. Ambiguous references
            // cannot authorize a transaction even when credentials are shared.
            $matches = Transaction::withoutGlobalScopes()->whereNull('deleted_at')
                ->where('gateway_transaction_id', $transactionId)->limit(2)->get();
            if ($matches->count() !== 1) {
                return $this->unverified();
            }
            $transaction = $matches->first();
            if ($transaction->payment_method !== 'stripe' || !$transaction->environment_id || !$transaction->order_id
                || (string) $transaction->payment_gateway_setting_id !== (string) $this->settings->getKey()
                || (string) $transaction->environment_id !== (string) $this->settings->environment_id
                || !in_array($this->settings->mode, ['sandbox', 'live'], true)
                || in_array(strtoupper($transaction->currency), ['BHD','JOD','KWD','OMR','TND'], true)) {
                return $this->unverified();
            }
            $receipt = $this->stripeClient->paymentIntents->retrieve($transactionId, []);
            $amount = StripeTierAmount::fromMajorUnits((string) $transaction->total_amount, (string) $transaction->currency);
            if (($receipt->id ?? null) !== $transactionId || ($receipt->status ?? null) !== 'succeeded'
                || ($receipt->livemode ?? null) !== ($this->settings->mode === 'live')
                || ($receipt->currency ?? null) !== strtolower($transaction->currency)
                || ($receipt->amount ?? null) !== $amount || ($receipt->amount_received ?? null) !== $amount
                || (string) ($receipt->metadata->transaction_id ?? '') !== (string) $transaction->getKey()
                || (string) ($receipt->metadata->order_id ?? '') !== (string) $transaction->order_id
                || (string) ($receipt->metadata->environment_id ?? '') !== (string) $transaction->environment_id) {
                return $this->unverified();
            }
            return ['success' => true, 'verified' => true, 'status' => 'succeeded',
                'transaction_id' => $transactionId, 'message' => 'Payment verified'];
        } catch (\Throwable $e) {
            // Do not return provider credentials, client secrets or customer details.
            return $this->unverified();
        }
    }

    private function unverified(): array
    {
        return ['success' => false, 'verified' => false, 'status' => 'unknown',
            'message' => 'No verified Stripe payment receipt.'];
    }

    /**
     * Process a refund
     *
     * @param Transaction $transaction
     * @param float|null $amount
     * @param string $reason
     * @return array
     */
    public function supportsRefunds(): bool
    {
        return true;
    }

    public function processRefund(Transaction $transaction, ?float $amount = null, string $reason = ''): array
    {
        // If no gateway transaction ID, we can't process a refund
        if (!$transaction->gateway_transaction_id) {
            return [
                'success' => false,
                'message' => 'No gateway transaction ID found'
            ];
        }

        if (!$this->stripeClient) {
            return [
                'success' => false,
                'message' => 'Stripe client not initialized'
            ];
        }

        try {
            // If amount is not specified, refund the full amount
            if ($amount === null) {
                $amount = (float) $transaction->total_amount;
            }

            // KURSA Phase 5 (doc §9.9): real Stripe Refunds API call. Zero-decimal
            // currencies are not converted to cents by *100; keep the common case
            // (USD) correct — smallest unit = amount * 100.
            $params = [
                'amount' => (int) round($amount * 100),
                'metadata' => [
                    'reason' => $reason,
                    'transaction_id' => $transaction->transaction_id,
                ],
            ];
            if ($reason !== '') {
                // Stripe only accepts a fixed enum for `reason`; free text goes to
                // metadata (above). Send a valid enum value when it maps cleanly.
                $mapped = in_array($reason, ['duplicate', 'fraudulent', 'requested_by_customer'], true)
                    ? $reason
                    : 'requested_by_customer';
                $params['reason'] = $mapped;
            }

            // The stored gateway reference may be a PaymentIntent (pi_) or a
            // Charge (ch_). Stripe's Refund accepts either key.
            $ref = (string) $transaction->gateway_transaction_id;
            if (str_starts_with($ref, 'pi_')) {
                $params['payment_intent'] = $ref;
            } else {
                $params['charge'] = $ref;
            }

            $refund = $this->stripeClient->refunds->create($params);

            $status = $refund->status ?? 'pending';
            // Stripe returns 'succeeded' synchronously for card refunds and
            // 'pending' for async ones (confirmed later via charge.refunded).
            $confirmed = $status === 'succeeded';

            return [
                'success' => true,
                'message' => 'Refund processed successfully',
                'refund_id' => $refund->id,
                'transaction_id' => $transaction->gateway_transaction_id,
                'amount' => $amount,
                'currency' => $transaction->currency,
                'reason' => $reason,
                'created' => $refund->created ?? time(),
                'status' => $status,
                'confirmed' => $confirmed,
                'response' => json_decode(json_encode($refund), true),
            ];
        } catch (StripeApiException $e) {
            Log::error('Stripe refund error: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Refund processing failed: ' . $e->getMessage(),
                'error' => $e->getMessage(),
                'error_code' => $e->getCode(),
            ];
        } catch (\Exception $e) {
            Log::error('Stripe refund error: ' . $e->getMessage());
            
            return [
                'success' => false,
                'message' => 'Refund processing failed: ' . $e->getMessage(),
                'error' => $e->getMessage(),
                'error_code' => $e->getCode()
            ];
        }
    }
    
    /**
     * Get payment gateway configuration
     *
     * @return array
     */
    public function getConfig(): array
    {
        return [
            'name' => 'Stripe',
            'code' => 'stripe',
            'description' => 'Accept payments with Stripe',
            'is_enabled' => true,
            'mode' => $this->settings->mode,
            'supports' => [
                'credit_card' => true,
                'apple_pay' => true,
                'google_pay' => true,
                'sepa' => true,
                'sofort' => true,
                'ideal' => true,
                'bancontact' => true,
                'giropay' => true,
                'p24' => true,
                'eps' => true,
                'multibanco' => true,
                'wechat' => true,
                'alipay' => true
            ],
            'client_side' => true,
            'requires_3ds' => true,
            'webhook_url' => $this->settings->webhook_url,
            'publishable_key' => $this->settings->getSetting('publishable_key'),
            'test_mode' => $this->settings->mode === 'sandbox'
        ];
    }
    
    /**
     * Verify webhook signature
     *
     * @param mixed $payload
     * @param string $signature
     * @param string $secret
     * @return bool
     */
    public function verifyWebhookSignature($payload, string $signature, string $secret): bool
    {
        try {
            // Use Stripe's SDK to verify the signature
            $event = \Stripe\Webhook::constructEvent(
                $payload,
                $signature,
                $secret ?: $this->webhookSecret
            );
            
            return true;
        } catch (\UnexpectedValueException $e) {
            // Invalid payload
            Log::error('Stripe webhook error: Invalid payload: ' . $e->getMessage());
            return false;
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            // Invalid signature
            Log::error('Stripe webhook error: Invalid signature: ' . $e->getMessage());
            return false;
        } catch (\Exception $e) {
            // Other error
            Log::error('Stripe webhook error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Create a payment link for an invoice (stub implementation)
     *
     * @param \App\Models\Invoice $invoice
     * @return string
     */
    public function createInvoicePaymentLink(\App\Models\Invoice $invoice)
    {
        // TODO: Implement real Stripe invoice payment link creation
        return 'https://dummy.stripe.com/pay/' . $invoice->id;
    }
}
