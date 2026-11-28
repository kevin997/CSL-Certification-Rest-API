<?php

namespace App\Services\PaymentGateways;

use App\Models\Environment;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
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

            // Convert amount to XAF since TaraMoney primarily works with XAF currency
            $amountInXAF = $transaction->convertToXAF();

            // If conversion failed, log error and use original amount
            if ($amountInXAF === null) {
                Log::warning('[TaraMoneyGateway] Currency conversion to XAF failed. Using original amount.', [
                    'transaction_id' => $transaction->transaction_id,
                    'original_currency' => $transaction->currency,
                    'original_amount' => $transaction->total_amount,
                ]);
                $amountInXAF = $transaction->total_amount;
            }

            // Log the conversion details
            Log::info('[TaraMoneyGateway] Currency conversion for payment', [
                'transaction_id' => $transaction->transaction_id,
                'original_currency' => $transaction->currency,
                'original_amount' => $transaction->total_amount,
                'converted_amount_xaf' => $amountInXAF,
            ]);

            // Create return and webhook URLs — TaraMoney rejects any HTTP link
            $callbackEnvironmentId = $this->settings->environment_id ?: ($environmentId ?: 'platform');
            $returnUrl = $this->ensureHttps(
                $paymentData['return_url']
                    ?? $paymentData['success_url']
                    ?? $this->settings->success_url
                    ?? route('api.transactions.callback.success', ['environment_id' => $callbackEnvironmentId])
            );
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
                'productPrice' => (int) $amountInXAF,
                'productDescription' => $productDescription,
                'productPictureUrl' => $productPictureUrl,
                'returnUrl' => $returnUrl,
                'webHookUrl' => $webhookUrl,
            ];

            Log::info('[TaraMoneyGateway] Prepared TaraMoney payment link request', [
                'transaction_id' => $transaction->transaction_id,
                'business_id_present' => ! empty($this->businessId),
                'product_id' => $requestData['productId'],
                'amount_xaf' => $requestData['productPrice'],
                'return_url' => $returnUrl,
                'webhook_url' => $webhookUrl,
            ]);

            // Generate payment link using TaraMoney Payment Links API
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ])
                ->timeout(15)
                ->retry(3, 1000, function ($exception) {
                    // Only retry on connection/timeout errors, not 4xx client errors
                    return $exception instanceof ConnectionException;
                })
                ->post($this->apiBaseUrl.'/paymentlinks', $requestData);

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

            // Convert amount to XAF
            $amountInXAF = $transaction->convertToXAF();
            if ($amountInXAF === null) {
                $amountInXAF = $transaction->total_amount;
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
                'productPrice' => (int) $amountInXAF,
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

    /**
     * Reuse the KURSA receipt lookups for one staged, already-bound Marketplace
     * reference, amount and merchant. Marketplace payment links set an exact
     * whole FCFA price; Tara can omit currency in its authenticated receipts.
     * This neither creates a checkout nor settles a core order.
     */
    public function verifySandboxMarketplaceReceipt(string $reference, int $expectedXaf): array
    {
        $unknown = ['verified' => false, 'status' => 'unknown'];
        if (! app()->environment('staging', 'testing')
            || $this->settings?->mode !== 'sandbox'
            || (int) $this->settings?->environment_id !== 15
            || $this->settings?->getSetting('test_mode') !== true
            || $this->settings?->getSetting('test_business_id') !== $this->businessId
            || $this->settings?->getSetting('test_api_key') !== $this->apiKey
            || ! is_string($this->apiKey) || $this->apiKey === ''
            || ! is_string($this->businessId) || $this->businessId === ''
            || ! preg_match('/\Akursa-marketplace-[0-9a-f-]{36}\z/', $reference)
            || $expectedXaf < 1 || $expectedXaf > 10000000) {
            return $unknown;
        }

        $lookup = new Transaction([
            'transaction_id' => $reference, 'converted_amount' => $expectedXaf,
            'expected_amount' => $expectedXaf, 'expected_currency' => 'XAF',
        ]);
        try {
            $result = $this->verifyViaStatusApi($lookup, strictMarketplaceXaf: true);

            return ($result['status'] ?? null) === 'unknown'
                ? ($this->verifyViaPaidList($lookup, strictMarketplaceXaf: true) ?? $result)
                : $result;
        } catch (ConnectionException) {
            return $unknown;
        }
    }

    private function verifyViaStatusApi(Transaction $transaction, bool $strictMarketplaceXaf = false): array
    {
        $request = Http::timeout($strictMarketplaceXaf ? 5 : 20);
        if ($strictMarketplaceXaf) {
            $request->connectTimeout(3)->withOptions(['allow_redirects' => false]);
        }
        $response = $request->post($this->apiBaseUrl.'/transactions/status', [
            'apiKey' => $this->apiKey,
            'businessId' => $this->businessId,
            'productId' => $transaction->transaction_id,
        ]);

        if (! $response->successful()) {
            return ['success' => false, 'verified' => false, 'status' => 'unknown'];
        }

        $body = $response->json();
        $payload = $body['payload'] ?? null;
        $payment = $strictMarketplaceXaf && is_array($payload) ? $payload : (is_string($payload) ? json_decode($payload, true) : null);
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
        if (($strictMarketplaceXaf && ! $this->matchesMarketplaceHostedReceipt($payment, 'amount', 'paymentId', $expectedXaf))
            || $expectedXaf === null || ! is_numeric($paidXaf)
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
    private function verifyViaPaidList(Transaction $transaction, bool $strictMarketplaceXaf = false): ?array
    {
        $expectedXaf = $transaction->converted_amount;
        if ($expectedXaf === null || ! is_numeric($expectedXaf)) {
            return null;
        }

        for ($start = 0; $start < ($strictMarketplaceXaf ? 100 : 500); $start += 100) {
            $request = Http::timeout($strictMarketplaceXaf ? 5 : 20);
            if ($strictMarketplaceXaf) {
                $request->connectTimeout(3)->withOptions(['allow_redirects' => false]);
            }
            $response = $request->post($this->apiBaseUrl.'/paid/transactionlist', [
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
                if (($strictMarketplaceXaf
                        && ! $this->matchesMarketplaceHostedReceipt($item, 'dailyAmount', 'identifier', $expectedXaf))
                    || ! is_numeric($paidXaf) || (int) $paidXaf !== (int) $expectedXaf) {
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

    private function matchesMarketplaceHostedReceipt(array $receipt, string $amountKey, string $paymentIdKey, mixed $expected): bool
    {
        // Tara's paymentlinks productPrice is denominated in whole FCFA. Its
        // authenticated XAF receipts can omit currency; a conflicting supplied
        // currency is still invalid. The receipt must name the bound merchant.
        $merchant = $receipt['businessId'] ?? null;
        $paymentId = $receipt[$paymentIdKey] ?? null;
        $amount = $receipt[$amountKey] ?? null;
        foreach (['currency', 'currencyCode', 'currency_code'] as $field) {
            if (array_key_exists($field, $receipt) && $receipt[$field] !== 'XAF') {
                return false;
            }
        }

        return (is_string($merchant) || is_int($merchant))
            && hash_equals((string) $this->businessId, (string) $merchant)
            && is_string($paymentId) && trim($paymentId) !== '' && strlen($paymentId) <= 191
            && (is_int($amount) || (is_string($amount) && preg_match('/\A[1-9][0-9]{0,9}(?:\.0{1,2})?\z/', $amount)))
            && (int) $amount === (int) $expected;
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
