<?php

namespace App\Services\PaymentGateways;

use App\Models\Environment;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Services\Subscriptions\TaraTierReceipt;
use App\Support\Tenancy\TenantUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TaraMoneyGateway implements PaymentGatewayInterface
{
    /**
     * TaraMoney API Key
     *
     * @var string
     */
    protected $apiKey;

    /**
     * TaraMoney Business ID
     *
     * @var string
     */
    protected $businessId;

    /**
     * TaraMoney Webhook Secret
     *
     * @var string
     */
    protected $webhookSecret;

    /**
     * TaraMoney API base URL
     *
     * @var string
     */
    protected $apiBaseUrl = 'https://www.dklo.co/api/tara';

    /**
     * Gateway settings
     *
     * @var PaymentGatewaySetting
     */
    protected $settings;

    /**
     * Initialize the payment gateway with settings
     */
    public function initialize(PaymentGatewaySetting $settings): void
    {
        $this->settings = $settings;

        // Extract API credentials from settings with detailed logging
        $this->apiKey = $settings->getSetting('api_key');
        $this->businessId = $settings->getSetting('business_id');
        $this->webhookSecret = $settings->getSetting('webhook_secret');

        // Check for test mode and use appropriate keys
        $isTestMode = $settings->getSetting('test_mode', false);
        if ($isTestMode) {
            // Try to get sandbox keys if in test mode
            $testApiKey = $settings->getSetting('test_api_key');
            $testBusinessId = $settings->getSetting('test_business_id');

            if (! empty($testApiKey) && ! empty($testBusinessId)) {
                $this->apiKey = $testApiKey;
                $this->businessId = $testBusinessId;
                Log::info('[TaraMoneyGateway] Using sandbox API credentials');
            }
        }

        // Enhanced logging for TaraMoney initialization
        Log::info('[TaraMoneyGateway] Initializing TaraMoney client', [
            'gateway_id' => $settings->id,
            'gateway_code' => $settings->code,
            'environment_id' => $settings->environment_id,
            'api_key_present' => ! empty($this->apiKey),
            'business_id_present' => ! empty($this->businessId),
            'webhook_secret_present' => ! empty($this->webhookSecret),
            'test_mode' => $isTestMode,
        ]);

        // Check if API credentials are available before initializing
        if (empty($this->apiKey) || empty($this->businessId)) {
            Log::error('[TaraMoneyGateway] Missing API credentials', [
                'gateway_id' => $settings->id,
                'gateway_code' => $settings->code,
                'environment_id' => $settings->environment_id,
            ]);
            throw new \Exception('TaraMoney API credentials are missing. Please check your payment gateway settings.');
        }
    }

    /**
     * Create a payment session/intent
     *
     * This method creates a TaraMoney payment link and returns it for redirection
     */
    public function createPayment(Transaction $transaction, array $paymentData = []): array
    {
        try {
            $environmentId = $transaction->environment_id ?: session('current_environment_id');

            // Get environment details
            $environment = null;
            if ($environmentId) {
                $environment = Environment::find($environmentId);
            }

            // Log before attempting to create payment
            Log::info('[TaraMoneyGateway] Attempting to create payment', [
                'transaction_id' => $transaction->id,
                'order_id' => $transaction->order_id,
                'amount' => $transaction->total_amount,
                'currency' => $transaction->currency,
                'api_key_present' => ! empty($this->apiKey),
                'business_id_present' => ! empty($this->businessId),
                'gateway_id' => $this->settings->id ?? null,
                'gateway_code' => $this->settings->code ?? null,
            ]);

            $amountInXAF = $this->prepareChargeAmount($transaction);
            if ($amountInXAF === null) {
                return ['success' => false, 'message' => 'An XAF checkout amount could not be confirmed. Try again shortly.'];
            }

            // Log the conversion details
            Log::info('[TaraMoneyGateway] Currency conversion for payment', [
                'transaction_id' => $transaction->transaction_id,
                'original_currency' => $transaction->currency,
                'original_amount' => $transaction->total_amount,
                'converted_amount_xaf' => $amountInXAF,
            ]);

            // Hosted Tara links use successUrl/errorUrl for the browser.
            // The merchant-scoped webhook remains the independent server path.
            $callbackEnvironmentId = $this->settings->environment_id ?: ($environmentId ?: 'platform');
            $reference = ['environment_id' => $callbackEnvironmentId, 'transaction_id' => $transaction->transaction_id];

            if ($transaction->order_id && $environment) {
                // Orders return to their own academy, even if another tenant
                // owns the gateway. Do not relay request-supplied return hosts.
                $checkoutPath = '/checkout/'.$environment->id;
                $successUrl = TenantUrl::to($environment, $checkoutPath.'/success', [
                    'order' => $transaction->order_id,
                    'transaction' => $transaction->transaction_id,
                    'gateway' => 'taramoney',
                ]);
                $errorUrl = TenantUrl::to($environment, $checkoutPath.'/failure');
            } else {
                $successUrl = $paymentData['return_url']
                    ?? $paymentData['success_url']
                    ?? $this->settings->success_url
                    ?? route('api.transactions.callback.success', $reference);
                $errorUrl = $paymentData['error_url']
                    ?? $paymentData['failure_url']
                    ?? $paymentData['cancel_url']
                    ?? $this->settings->failure_url
                    ?? route('api.transactions.callback.failure', $reference);
            }
            $webhookUrl = $this->ensureHttps(
                $paymentData['webhook_url']
                    ?? $this->settings->webhook_url
                    ?? route('api.transactions.webhook', ['gateway' => 'taramoney', 'environment_id' => $callbackEnvironmentId])
            );

            // Get product information from order
            $order = Order::find($transaction->order_id);
            $productName = 'Product';
            $productDescription = $transaction->description ?? 'Payment for certification services';
            $productPictureUrl = '';

            if ($order && $order->orderItems->isNotEmpty()) {
                $firstItem = $order->orderItems->first();
                $productName = $firstItem->product->name ?? 'Product';
                $productDescription = $firstItem->product->description ?? $productDescription;
                $productPictureUrl = $firstItem->product->image_url ?? '';
            }

            // Prepare payment data for TaraMoney Order API
            $requestData = [
                'apiKey' => $this->apiKey,
                'businessId' => $this->businessId,
                'productId' => $transaction->transaction_id,
                'productName' => $productName,
                'productPrice' => $amountInXAF,
                'productDescription' => $productDescription,
                'productPictureUrl' => $productPictureUrl,
                'successUrl' => $this->ensureHttps($successUrl),
                'errorUrl' => $this->ensureHttps($errorUrl),
                'webHookUrl' => $webhookUrl,
            ];

            Log::info('[TaraMoneyGateway] Prepared TaraMoney payment link request', [
                'transaction_id' => $transaction->transaction_id,
                'business_id_present' => ! empty($this->businessId),
                'product_id' => $requestData['productId'],
                'amount_xaf' => $requestData['productPrice'],
                'success_url' => $successUrl,
                'error_url' => $errorUrl,
                'webhook_url' => $webhookUrl,
            ]);

            // Generate payment link using TaraMoney Payment Links API
            $http = Http::withHeaders([
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ])
                ->timeout(15);
            // Creating a Tara link is not idempotent. For an explicitly purchased
            // course period, an ambiguous response must be reconciled, not retried.
            if (!$this->isTierTransaction($transaction)) {
                $http->retry(3, 1000, fn ($exception) => $exception instanceof ConnectionException);
            }
            $response = $http->post($this->apiBaseUrl.'/paymentlinks', $requestData);

            // Check if the request was successful
            if ($response->successful()) {
                $responseData = $response->json();

                // Check if payment links were generated
                // TaraMoney may return status 'SUCCESS' or 'success', and message 'API_ORDER_SUCESSFULL' (legacy typo)
                $statusVal = strtoupper($responseData['status'] ?? '');
                $messageVal = $responseData['message'] ?? $responseData['error'] ?? '';
                $isSuccess = $statusVal === 'SUCCESS' ||
                             in_array($messageVal, ['API_ORDER_SUCESSFULL', 'API_ORDER_SUCCESSFUL', 'Link successfully generated']);

                if ($isSuccess) {
                    // Generate a unique gateway transaction ID
                    $gatewayId = $transaction->transaction_id;

                    // Update transaction with gateway ID
                    $transaction->gateway_transaction_id = $gatewayId;
                    $transaction->payment_gateway_setting_id = $this->settings->id;
                    $transaction->gateway_response = $responseData;
                    $transaction->save();

                    Log::info('[TaraMoneyGateway] Payment links created successfully', [
                        'transaction_id' => $transaction->id,
                        'gateway_transaction_id' => $gatewayId,
                        'whatsapp_link' => $responseData['whatsappLink'] ?? null,
                        'telegram_link' => $responseData['telegramLink'] ?? null,
                    ]);

                    // Return all payment links for user selection
                    // Use generalLink for direct redirect if available, otherwise show all options
                    $paymentLinks = [
                        'whatsapp' => $responseData['whatsappLink'] ?? null,
                        'telegram' => $responseData['telegramLink'] ?? null,
                        'dikalo' => $responseData['dikaloLink'] ?? null,
                        'sms' => $responseData['smsLink'] ?? null,
                    ];

                    // Filter out null links
                    $paymentLinks = array_filter($paymentLinks);

                    // Check if generalLink is available (new TaraMoney API)
                    $generalLink = $responseData['generalLink'] ?? null;
                    $hasGeneralLink = ! empty($generalLink);

                    return [
                        'success' => true,
                        'message' => $hasGeneralLink
                            ? 'Payment link created successfully.'
                            : 'Payment links created successfully. Choose your preferred payment method.',
                        'transaction_id' => $gatewayId,
                        'type' => $hasGeneralLink ? 'redirect_url' : 'payment_links',
                        'redirect_url' => $generalLink,
                        'general_link' => $generalLink,
                        'payment_links' => $paymentLinks,
                        'whatsapp_link' => $responseData['whatsappLink'] ?? null,
                        'telegram_link' => $responseData['telegramLink'] ?? null,
                        'dikalo_link' => $responseData['dikaloLink'] ?? null,
                        'sms_link' => $responseData['smsLink'] ?? null,
                        'card_link' => $responseData['cardLink'] ?? null,
                        'amount' => $transaction->total_amount,
                        'currency' => $transaction->currency,
                        'payment_method' => 'taramoney',
                        'payment_type' => 'taramoney',
                        'created' => time(),
                        'response' => $responseData,
                        'gateway_config' => $this->getConfig(),
                        'status' => 'pending',
                    ];
                } else {
                    Log::error('[TaraMoneyGateway] Payment link generation failed', [
                        'transaction_id' => $transaction->id,
                        'response' => $responseData,
                    ]);

                    return [
                        'success' => false,
                        'message' => $responseData['message'] ?? 'Failed to generate payment link',
                        'error_details' => $responseData['message'] ?? 'Unknown error',
                    ];
                }
            } else {
                Log::error('[TaraMoneyGateway] Failed to create payment', [
                    'transaction_id' => $transaction->id,
                    'status_code' => $response->status(),
                    'response' => $response->json() ?? $response->body(),
                ]);

                return [
                    'success' => false,
                    'message' => 'Failed to create payment with TaraMoney',
                    'error_details' => $response->json()['message'] ?? 'API request failed with status '.$response->status(),
                ];
            }
        } catch (\Exception $e) {
            Log::error('[TaraMoneyGateway] Exception while creating payment', [
                'transaction_id' => $transaction->id ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return [
                'success' => false,
                'message' => 'An error occurred while creating payment: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Create mobile money payment (Orange Money & MTN Money)
     *
     * @param  array  $paymentData  Must include 'phoneNumber'
     */
    public function createMobileMoneyPayment(Transaction $transaction, array $paymentData = []): array
    {
        try {
            $environmentId = $transaction->environment_id ?: session('current_environment_id');

            // Validate phone number
            if (empty($paymentData['phoneNumber'])) {
                return [
                    'success' => false,
                    'message' => 'Phone number is required for mobile money payment',
                ];
            }

            // Log before attempting to create payment
            Log::info('[TaraMoneyGateway] Attempting to create mobile money payment', [
                'transaction_id' => $transaction->id,
                'order_id' => $transaction->order_id,
                'amount' => $transaction->total_amount,
                'phone_number' => $paymentData['phoneNumber'],
            ]);

            $amountInXAF = $this->prepareChargeAmount($transaction);
            if ($amountInXAF === null) {
                return ['success' => false, 'message' => 'An XAF checkout amount could not be confirmed. Try again shortly.'];
            }

            // Create webhook URL — TaraMoney rejects any HTTP link
            $callbackEnvironmentId = $this->settings->environment_id ?: ($environmentId ?: 'platform');
            $webhookUrl = $this->ensureHttps(
                $paymentData['webhook_url']
                    ?? $this->settings->webhook_url
                    ?? route('api.transactions.webhook', ['gateway' => 'taramoney', 'environment_id' => $callbackEnvironmentId])
            );

            // Get product information
            $order = Order::find($transaction->order_id);
            $productName = 'Product';

            if ($order && $order->orderItems->isNotEmpty()) {
                $firstItem = $order->orderItems->first();
                $productName = $firstItem->product->name ?? 'Product';
            }

            // Prepare payment data for TaraMoney Mobile Money API
            $requestData = [
                'apiKey' => $this->apiKey,
                'businessId' => $this->businessId,
                'productId' => $transaction->transaction_id,
                'productName' => $productName,
                'productPrice' => $amountInXAF,
                'phoneNumber' => $paymentData['phoneNumber'],
                'webHookUrl' => $webhookUrl,
            ];

            // Initiate mobile money payment
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ])->post($this->apiBaseUrl.'/cmmobile', $requestData);

            if ($response->successful()) {
                $responseData = $response->json();

                if (isset($responseData['status']) && $responseData['status'] === 'SUCCESS') {
                    // Update transaction with gateway ID
                    $gatewayId = $responseData['paymentId'] ?? $transaction->transaction_id;
                    $transaction->gateway_transaction_id = $gatewayId;
                    $transaction->payment_gateway_setting_id = $this->settings->id;
                    $transaction->gateway_response = $responseData;
                    $transaction->save();

                    Log::info('[TaraMoneyGateway] Mobile money payment initiated successfully', [
                        'transaction_id' => $transaction->id,
                        'gateway_transaction_id' => $gatewayId,
                        'ussd_code' => $responseData['ussdCode'] ?? null,
                        'vendor' => $responseData['vendor'] ?? null,
                    ]);

                    return [
                        'success' => true,
                        'message' => $responseData['message'] ?? 'Please dial the USSD code to complete payment',
                        'transaction_id' => $gatewayId,
                        'ussd_code' => $responseData['ussdCode'] ?? null,
                        'vendor' => $responseData['vendor'] ?? null,
                        'type' => 'mobile_money',
                        'amount' => $transaction->total_amount,
                        'currency' => $transaction->currency,
                        'payment_method' => 'taramoney',
                        'payment_type' => 'mobile_money',
                        'created' => time(),
                        'response' => $responseData,
                        'gateway_config' => $this->getConfig(),
                        'status' => 'pending',
                    ];
                } else {
                    Log::error('[TaraMoneyGateway] Mobile money payment initiation failed', [
                        'transaction_id' => $transaction->id,
                        'response' => $responseData,
                    ]);

                    return [
                        'success' => false,
                        'message' => $responseData['message'] ?? 'Failed to initiate mobile money payment',
                        'error_details' => $responseData,
                    ];
                }
            } else {
                Log::error('[TaraMoneyGateway] Failed to create mobile money payment', [
                    'transaction_id' => $transaction->id,
                    'status_code' => $response->status(),
                    'response' => $response->json() ?? $response->body(),
                ]);

                return [
                    'success' => false,
                    'message' => 'Failed to create mobile money payment with TaraMoney',
                    'error_details' => $response->json()['message'] ?? 'API request failed',
                ];
            }
        } catch (\Exception $e) {
            Log::error('[TaraMoneyGateway] Exception while creating mobile money payment', [
                'transaction_id' => $transaction->id ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return [
                'success' => false,
                'message' => 'An error occurred while creating mobile money payment: '.$e->getMessage(),
            ];
        }
    }

    /** The actual whole-franc amount recorded by the Tara payment attempt. */
    public static function checkoutCharge(?Transaction $transaction): ?array
    {
        if ($transaction?->target_currency !== 'XAF' || ! is_numeric($transaction->converted_amount)) {
            return null;
        }

        $amount = (int) $transaction->converted_amount;

        return $amount > 0 ? ['currency' => 'XAF', 'amount' => $amount] : null;
    }

    private function prepareChargeAmount(Transaction $transaction): ?int
    {
        // A repeated Tara request for the same priced transaction must retain its original charge.
        if ($transaction->payment_gateway_setting_id === $this->settings->id
            && $transaction->target_currency === 'XAF'
            && (float) $transaction->original_amount === (float) $transaction->total_amount
            && (float) $transaction->converted_amount >= 1
        ) {
            return (int) $transaction->converted_amount;
        }

        $sourceCurrency = strtoupper((string) $transaction->currency);
        $converted = $sourceCurrency === 'XAF'
            ? (float) $transaction->total_amount
            : ($sourceCurrency === '' ? null : $transaction->convertToXAF());

        if ($converted === null || ! is_finite($converted) || $converted < 0.5 || $converted >= PHP_INT_MAX) {
            Log::warning('[TaraMoneyGateway] No valid XAF charge amount', ['transaction_id' => $transaction->transaction_id]);

            return null;
        }

        // Store exactly the whole-franc amount sent to Tara, even for a native XAF price.
        $charge = (int) round($converted, 0, PHP_ROUND_HALF_UP);
        $fields = [
            'payment_gateway_setting_id' => $this->settings->id,
            'converted_amount' => $charge,
            'target_currency' => 'XAF',
            'source_currency' => $sourceCurrency,
            'original_amount' => $transaction->total_amount,
        ];

        if ($sourceCurrency === 'XAF') {
            $fields += ['exchange_rate' => 1, 'conversion_provider' => 'identity', 'conversion_date' => now()];
        }

        if (! $transaction->forceFill($fields)->save()) {
            return null;
        }

        return $charge;
    }

    /**
     * Process a payment
     */
    public function processPayment(Transaction $transaction, array $paymentData = []): array
    {
        // Check if this is a mobile money payment request
        if (! empty($paymentData['phoneNumber']) && ! empty($paymentData['paymentType']) && $paymentData['paymentType'] === 'mobile_money') {
            return $this->createMobileMoneyPayment($transaction, $paymentData);
        }

        // Default to order link payment
        return $this->createPayment($transaction, $paymentData);
    }

    /**
     * Verify a payment
     */
    public function verifyPayment(string $transactionId): array
    {
        try {
            $transaction = Transaction::withoutGlobalScopes()
                ->where(function ($query) use ($transactionId) {
                    $query->where('transaction_id', $transactionId)
                        ->orWhere('gateway_transaction_id', $transactionId);
                })
                ->where('payment_gateway_setting_id', $this->settings->id)
                ->first();

            if (! $transaction) {
                return ['success' => false, 'verified' => false, 'status' => 'unknown'];
            }

            if ($this->isTierTransaction($transaction)) {
                return $this->verifyTierPayment($transaction);
            }
            $result = $this->verifyViaStatusApi($transaction);
            if (($result['verified'] ?? false) === true) {
                return $result;
            }

            // Payment Links products are not always resolvable through
            // /transactions/status ("PAYMENT_FOR_TRANSACTION_NOT_FOUND" even
            // while the collection exists), which left real payments pending
            // forever and triggered duplicate payment reminders. Fall back to
            // the provider's paid-collection list before giving up.
            $fallback = ($result['status'] ?? null) === 'unknown'
                ? $this->verifyViaPaidList($transaction)
                : null;
            if ($fallback !== null) {
                Log::info('[TaraMoneyGateway] Verified payment through paid collection list', [
                    'transaction_id' => $transaction->transaction_id,
                ]);

                return $fallback;
            }

            return $result;
        } catch (\Exception $e) {
            Log::error('[TaraMoneyGateway] Exception while verifying payment', [
                'transaction_id' => $transactionId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return [
                'success' => false,
                'message' => 'An error occurred while verifying payment: '.$e->getMessage(),
            ];
        }
    }

    private function isTierTransaction(Transaction $transaction): bool
    {
        if (! config('subscription-checkout.tara_tier_receipts', false) || $transaction->payment_method !== 'taramoney') {
            return false;
        }

        return $transaction->order_id && Order::withoutGlobalScopes()
            ->where('environment_id', $transaction->environment_id)
            ->whereNull('deleted_at')->find($transaction->order_id)?->hasSubscriptionTier() === true;
    }

    private function verifyTierPayment(Transaction $transaction): array
    {
        $unknown = ['success' => false, 'verified' => false, 'status' => 'unknown'];
        if ($this->settings->mode !== 'live' || $this->settings->getSetting('test_mode', false)
            || (int) $this->settings->environment_id !== (int) $transaction->environment_id
            || (int) $this->settings->id !== (int) $transaction->payment_gateway_setting_id
            || $transaction->payment_method !== 'taramoney' || $transaction->target_currency !== 'XAF'
            || !$transaction->expected_currency || $transaction->source_currency !== $transaction->expected_currency
            || $transaction->currency !== $transaction->expected_currency
            || !is_numeric($transaction->expected_amount) || !is_numeric($transaction->original_amount)
            || bccomp((string) $transaction->expected_amount, (string) $transaction->original_amount, 4) !== 0) {
            return $unknown;
        }
        $response = Http::timeout(15)->post($this->apiBaseUrl.'/transactions/status', [
            'apiKey' => $this->apiKey, 'businessId' => $this->businessId, 'productId' => $transaction->transaction_id,
        ]);
        $data = $response->json();
        $paid = $response->successful() && is_array($data)
            ? TaraTierReceipt::fromStatus($data, (string) $this->businessId, $transaction->transaction_id, (string) $transaction->converted_amount)
            : null;
        return $paid === null ? $unknown : $paid + [
            'success'=>true, 'verified'=>true, 'status'=>'success', 'verified_via'=>'tier_status_api',
            'amount'=>$transaction->expected_amount, 'currency'=>$transaction->expected_currency,
            'gateway_setting_id'=>(int) $transaction->payment_gateway_setting_id,
        ];
    }

    private function verifyViaStatusApi(Transaction $transaction): array
    {
        $response = Http::timeout(20)->post($this->apiBaseUrl.'/transactions/status', [
            'apiKey' => $this->apiKey,
            'businessId' => $this->businessId,
            'productId' => $transaction->transaction_id,
        ]);

        if (! $response->successful()) {
            return ['success' => false, 'verified' => false, 'status' => 'unknown'];
        }

        $body = $response->json();
        $payment = json_decode((string) ($body['payload'] ?? ''), true);
        if (! is_array($payment)
            || (string) ($payment['productId'] ?? '') !== $transaction->transaction_id
            || ! hash_equals((string) $this->businessId, (string) ($payment['businessId'] ?? ''))
        ) {
            return ['success' => false, 'verified' => false, 'status' => 'unknown'];
        }

        $outerStatus = strtoupper((string) ($body['status'] ?? ''));
        $paymentStatus = strtoupper((string) ($payment['status'] ?? ''));
        if ($outerStatus !== 'SUCCESS' || $paymentStatus !== 'SUCCESS') {
            return ['success' => true, 'verified' => false, 'status' => 'pending'];
        }

        $expectedXaf = $transaction->converted_amount;
        $paidXaf = $payment['amount'] ?? null;
        if ($expectedXaf === null || ! is_numeric($paidXaf)
            || (int) $paidXaf !== (int) $expectedXaf
            || empty($payment['paymentId'])) {
            Log::warning('[TaraMoneyGateway] Paid transaction failed amount or ID validation', [
                'transaction_id' => $transaction->transaction_id,
            ]);

            return ['success' => false, 'verified' => false, 'status' => 'unknown'];
        }

        return [
            'success' => true,
            'verified' => true,
            'status' => 'success',
            'paymentId' => (string) $payment['paymentId'],
            'productId' => $transaction->transaction_id,
            'amount' => (float) ($transaction->expected_amount ?? $transaction->total_amount),
            'currency' => $transaction->expected_currency ?: $transaction->currency,
            'paid_amount_xaf' => (int) $paidXaf,
            'provider_transaction_id' => $body['transactionId'] ?? null,
        ];
    }

    /**
     * Last-resort verification for Payment Links: find the product in Tara's
     * paid-collections list and validate the captured amount.
     */
    private function verifyViaPaidList(Transaction $transaction): ?array
    {
        $expectedXaf = $transaction->converted_amount;
        if ($expectedXaf === null || ! is_numeric($expectedXaf)) {
            return null;
        }

        for ($start = 0; $start < 500; $start += 100) {
            $response = Http::timeout(20)->post($this->apiBaseUrl.'/paid/transactionlist', [
                'apiKey' => $this->apiKey,
                'businessId' => $this->businessId,
                'start' => $start,
                'size' => 100,
            ]);

            if (! $response->successful()) {
                return null;
            }

            $items = $response->json()['transactionList'] ?? [];
            if (! is_array($items) || $items === []) {
                return null;
            }

            foreach ($items as $item) {
                if ((string) ($item['productId'] ?? '') !== $transaction->transaction_id) {
                    continue;
                }

                $paidXaf = $item['dailyAmount'] ?? null;
                if (! is_numeric($paidXaf) || (int) $paidXaf !== (int) $expectedXaf) {
                    Log::warning('[TaraMoneyGateway] Paid collection failed amount validation', [
                        'transaction_id' => $transaction->transaction_id,
                        'expected_xaf' => $expectedXaf,
                        'paid_xaf' => $paidXaf,
                    ]);

                    return null;
                }

                return [
                    'success' => true,
                    'verified' => true,
                    'status' => 'success',
                    'paymentId' => (string) ($item['identifier'] ?? ''),
                    'productId' => $transaction->transaction_id,
                    'amount' => (float) ($transaction->expected_amount ?? $transaction->total_amount),
                    'currency' => $transaction->expected_currency ?: $transaction->currency,
                    'paid_amount_xaf' => (int) $paidXaf,
                    'verified_via' => 'paid_collection_list',
                ];
            }

            if (count($items) < 100) {
                return null;
            }
        }

        return null;
    }

    /**
     * Process a refund
     */
    public function supportsRefunds(): bool
    {
        return false;
    }

    public function processRefund(Transaction $transaction, ?float $amount = null, string $reason = ''): array
    {
        // TaraMoney does not support automatic refunds via API — handled through
        // the manual refund path (KURSA Phase 5, doc §9.9).
        Log::warning('[TaraMoneyGateway] Refund requested but not supported via API', [
            'transaction_id' => $transaction->id,
            'gateway_transaction_id' => $transaction->gateway_transaction_id,
            'amount' => $amount,
            'reason' => $reason,
        ]);

        return [
            'success' => false,
            'unsupported' => true,
            'message' => 'Refunds are not supported automatically via TaraMoney. Please process the refund manually.',
        ];
    }

    /**
     * Get payment gateway configuration for the current environment
     */
    public function getConfig(): array
    {
        return [
            'gateway' => 'taramoney',
            'display_name' => $this->settings->getSetting('display_name', 'TaraMoney'),
            'description' => $this->settings->getSetting('description', 'Pay with TaraMoney (WhatsApp, Telegram, Mobile Money)'),
            'logo_url' => $this->settings->getSetting('logo_url', ''),
            'supported_currencies' => explode(',', $this->settings->getSetting('supported_currencies', 'XAF,XOF')),
            'supports_mobile_money' => true,
            'supports_messaging_apps' => true,
            'redirect_payment' => true,
        ];
    }

    /**
     * Verify webhook signature
     *
     * @param  mixed  $payload
     */
    public function verifyWebhookSignature($payload, string $signature, string $secret): bool
    {
        try {
            // TaraMoney uses webhook secret for verification
            // The signature verification logic depends on how TaraMoney signs webhooks

            Log::info('[TaraMoneyGateway] Verifying webhook signature', [
                'payload_present' => ! empty($payload),
                'signature_present' => ! empty($signature),
                'secret_present' => ! empty($secret),
            ]);

            // For now, we'll use the webhook secret directly
            // Update this based on TaraMoney's actual webhook signature verification method
            $webhookSecret = $secret ?: $this->webhookSecret;

            if (empty($webhookSecret)) {
                Log::warning('[TaraMoneyGateway] No webhook secret configured, skipping signature verification');

                return true; // Allow webhook if no secret is configured
            }

            // Implement actual signature verification based on TaraMoney documentation
            // This is a placeholder implementation
            return true;
        } catch (\Exception $e) {
            Log::error('[TaraMoneyGateway] Exception while verifying webhook signature', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Ensure a URL uses HTTPS — TaraMoney rejects HTTP links.
     */
    private function ensureHttps(string $url): string
    {
        if (str_starts_with($url, 'http://')) {
            return 'https://'.substr($url, 7);
        }

        return $url;
    }

    /**
     * Create a payment link for an invoice
     *
     * @return string
     */
    public function createInvoicePaymentLink(Invoice $invoice)
    {
        try {
            // Create a transaction for the invoice
            $transaction = new Transaction;
            $transaction->invoice_id = $invoice->id;
            $transaction->environment_id = $invoice->environment_id;
            $transaction->customer_id = $invoice->customer_id;
            $transaction->amount = $invoice->total_amount;
            $transaction->total_amount = $invoice->total_amount;
            $transaction->currency = $invoice->currency ?? 'XAF';
            $transaction->description = 'Payment for invoice #'.$invoice->invoice_number;
            $transaction->status = Transaction::STATUS_PENDING;
            $transaction->transaction_id = 'TXN_'.Str::uuid();
            $transaction->save();

            // Create payment using the transaction
            $result = $this->createPayment($transaction, []);

            if ($result['success']) {
                return $result['checkout_url'] ?? $result['dikalo_link'] ?? '';
            }

            Log::error('[TaraMoneyGateway] Failed to create invoice payment link', [
                'invoice_id' => $invoice->id,
                'result' => $result,
            ]);

            return '';
        } catch (\Exception $e) {
            Log::error('[TaraMoneyGateway] Exception while creating invoice payment link', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);

            return '';
        }
    }
}
