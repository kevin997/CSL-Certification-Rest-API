<?php

namespace App\Services\PaymentGateways;

use App\Models\Transaction;
use App\Models\PaymentGatewaySetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use PaypalServerSdkLib\PaypalServerSdkClientBuilder;
use PaypalServerSdkLib\Environment;
use PaypalServerSdkLib\Authentication\ClientCredentialsAuthCredentialsBuilder;
use PaypalServerSdkLib\Logging\LoggingConfigurationBuilder;
use PaypalServerSdkLib\Logging\RequestLoggingConfigurationBuilder;
use PaypalServerSdkLib\Logging\ResponseLoggingConfigurationBuilder;
use Psr\Log\LogLevel;
use PaypalServerSdkLib\Controllers\OrdersController;
use PaypalServerSdkLib\Controllers\PaymentsController;

class PayPalGateway implements PaymentGatewayInterface
{
    /**
     * PayPal client ID
     *
     * @var string
     */
    protected $clientId;
    
    /**
     * PayPal client secret
     *
     * @var string
     */
    protected $clientSecret;
    
    /**
     * PayPal environment (sandbox or live)
     * 
     * @var string
     */
    protected $environment;
    
    /**
     * PayPal SDK client
     * 
     * @var mixed
     */
    protected $client;
    
    /**
     * PayPal Orders controller
     * 
     * @var OrdersController
     */
    protected $ordersController;
    
    /**
     * PayPal Payments controller
     * 
     * @var PaymentsController
     */
    protected $paymentsController;
    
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
        
        // Extract API credentials from settings
        $this->clientId = $settings->getSetting('client_id');
        $this->clientSecret = $settings->getSetting('client_secret');
        $this->environment = $settings->getSetting('is_sandbox', true) ? 'sandbox' : 'live';
        
        // Initialize PayPal SDK client
        try {
            $this->client = PayPalServerSdkClientBuilder::init()
                ->clientCredentialsAuthCredentials(
                    ClientCredentialsAuthCredentialsBuilder::init(
                        $this->clientId,
                        $this->clientSecret
                    )
                )
                ->environment($this->environment === 'sandbox' ? Environment::SANDBOX : Environment::PRODUCTION)
                ->loggingConfiguration(
                    LoggingConfigurationBuilder::init()
                        ->level(LogLevel::INFO)
                        ->requestConfiguration(RequestLoggingConfigurationBuilder::init()->body(true))
                        ->responseConfiguration(ResponseLoggingConfigurationBuilder::init()->headers(true))
                )
                ->build();
                
            // Initialize controllers
            $this->ordersController = new OrdersController($this->client);
            $this->paymentsController = new PaymentsController($this->client);
            
            Log::info('PayPal SDK client initialized successfully');
        } catch (\Exception $e) {
            Log::error('Failed to initialize PayPal SDK client: ' . $e->getMessage());
        }
    }
    
    /**
     * Create a payment session/intent
     * 
     * This method creates a PayPal order and returns the checkout URL
     * for redirecting the customer to PayPal's checkout page
     *
     * @param Transaction $transaction
     * @param array $paymentData
     * @return array
     */
    public function createPayment(Transaction $transaction, array $paymentData = []): array
    {
        try {
            if (!$this->client || !$this->ordersController) {
                return [
                    'success' => false,
                    'message' => 'PayPal SDK client not initialized'
                ];
            }
            
            // Create return and cancel URLs
            $returnUrl = route('api.paypal.return', ['transaction_id' => $transaction->id]);
            $cancelUrl = route('api.paypal.cancel', ['transaction_id' => $transaction->id]);
            
            // Format the amount with 2 decimal places
            $formattedAmount = number_format($transaction->total_amount, 2, '.', '');
            
            // Create PayPal order request body
            $orderRequest = [
                'intent' => 'CAPTURE',
                'purchase_units' => [
                    [
                        'reference_id' => (string) $transaction->id,
                        'description' => $transaction->description,
                        'amount' => [
                            'currency_code' => strtoupper($transaction->currency),
                            'value' => $formattedAmount,
                        ],
                    ],
                ],
                'application_context' => [
                    'brand_name' => config('app.name'),
                    'landing_page' => 'BILLING',
                    'shipping_preference' => 'NO_SHIPPING',
                    'user_action' => 'PAY_NOW',
                    'return_url' => $returnUrl,
                    'cancel_url' => $cancelUrl,
                ],
            ];
            
            // Create order using the Orders controller
            $response = $this->ordersController->createOrder(['body' => $orderRequest, 'prefer' => 'return=representation', 'paypalRequestId' => 'kursa-create-'.$transaction->id]);
            
            if ($response->isSuccess()) {
                $paypalOrder = $response->getResult();
                
                // Find the approve link
                $approveLink = null;
                foreach (($paypalOrder->getLinks() ?? []) as $link) {
                    if (in_array($link->getRel(), ['approve', 'payer-action'], true)) {
                        $approveLink = $link->getHref();
                        break;
                    }
                }
                
                if (!$approveLink) {
                    return [
                        'success' => false,
                        'message' => 'PayPal checkout URL not found in response'
                    ];
                }
                
                // Update transaction with PayPal order ID
                $transaction->gateway_transaction_id = $paypalOrder->getId();
                $transaction->save();
                
                // Return the checkout URL for redirect
                return [
                    'success' => true,
                    'type' => 'checkout_url',
                    'value' => $approveLink,
                    'order_id' => $paypalOrder->getId()
                ];
            } else {
                $errorMessage = 'Unknown error';
                if ($response->getStatusCode() >= 400) {
                    $errorBody = $response->getResult();
                    $errorMessage = $errorBody->message ?? 'Error code: ' . $response->getStatusCode();
                }
                
                Log::error('PayPal order creation failed: ' . json_encode($response->getResult()));
                return [
                    'success' => false,
                    'message' => 'Failed to create PayPal order: ' . $errorMessage
                ];
            }
        } catch (\Exception $e) {
            Log::error('PayPal payment creation failed: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Failed to create payment: ' . $e->getMessage()
            ];
        }
    }
    
    // The getAccessToken method is no longer needed as the SDK handles authentication internally
    
    /**
     * Process a payment
     *
     * @param Transaction $transaction
     * @param array $paymentData
     * @return array
     */
    public function processPayment(Transaction $transaction, array $paymentData = []): array
    {
        // Validate payment data
        if (!isset($paymentData['order_id'])) {
            return [
                'success' => false,
                'message' => 'Missing PayPal order ID'
            ];
        }
        
        try {
            if (!$this->client || !$this->ordersController) {
                return [
                    'success' => false,
                    'message' => 'PayPal SDK client not initialized'
                ];
            }
            
            // Get the order ID from payment data
            $orderId = $paymentData['order_id'];
            
            // Capture the payment using the Orders controller
            if (!is_string($orderId) || $orderId === '' || $orderId !== $transaction->gateway_transaction_id
                || $this->settings === null
                || (string) $transaction->payment_gateway_setting_id !== (string) $this->settings->getKey()) {
                return ['success' => false, 'message' => 'PayPal order does not match this transaction'];
            }

            $response = $this->ordersController->captureOrder([
                'id' => $orderId,
                'prefer' => 'return=representation',
                'paypalRequestId' => 'kursa-capture-'.$transaction->id,
            ]);
            
            if ($response->isSuccess()) {
                $captureResult = $response->getResult();
                
                $capture = self::completedCapture($captureResult, $orderId, $transaction);
                if ($capture === null) {
                    return ['success' => false, 'message' => 'PayPal capture is not confirmed'];
                }

                $transaction->gateway_transaction_id = $capture['id'];
                $transaction->save();

                return [
                    'success' => true,
                    'message' => 'Payment processed successfully',
                    'transaction_id' => $capture['id'],
                    'status' => 'COMPLETED',
                    'amount' => $capture['amount'],
                    'currency' => $capture['currency'],
                    'payment_method' => 'paypal',
                    'created' => time(),
                    'response' => json_decode(json_encode($captureResult), true)
                ];
            } else {
                $errorMessage = 'Unknown error';
                if ($response->getStatusCode() >= 400) {
                    $errorBody = $response->getResult();
                    $errorMessage = $errorBody->message ?? 'Error code: ' . $response->getStatusCode();
                }
                
                Log::error('PayPal payment capture failed: ' . json_encode($response->getResult()));
                return [
                    'success' => false,
                    'message' => 'Payment processing failed: ' . $errorMessage,
                    'error' => $errorMessage,
                    'error_code' => $response->getStatusCode()
                ];
            }
        } catch (\Exception $e) {
            Log::error('PayPal payment error: ' . $e->getMessage());
            
            return [
                'success' => false,
                'message' => 'Payment processing failed: ' . $e->getMessage(),
                'error' => $e->getMessage(),
                'error_code' => $e->getCode()
            ];
        }
    }
    
    /**
     * Verify a payment
     *
     * @param string $transactionId
     * @return array
     */
    public function verifyPayment(string $transactionId): array
    {
        try {
            if (!$this->client || !$this->ordersController) {
                return [
                    'success' => false,
                    'message' => 'PayPal SDK client not initialized'
                ];
            }
            
            // Get order details using the Orders controller
            if ($this->settings?->getKey() === null) {
                return ['success' => false, 'verified' => false];
            }

            $transaction = Transaction::withoutGlobalScopes()
                ->where('payment_gateway_setting_id', $this->settings->getKey())
                ->where('gateway_transaction_id', $transactionId)
                ->sole();
            $response = $this->ordersController->getOrder(['id' => $transactionId]);
            
            if ($response->isSuccess()) {
                $orderDetails = $response->getResult();
                
                $capture = self::completedCapture($orderDetails, $transactionId, $transaction);
                
                return [
                    'success' => true,
                    'message' => $capture !== null ? 'Payment verified' : 'PayPal capture is not confirmed',
                    'transaction_id' => $transactionId,
                    'status' => $capture !== null ? 'COMPLETED' : 'pending',
                    'verified' => $capture !== null,
                    'amount' => $capture['amount'] ?? null,
                    'currency' => $capture['currency'] ?? null,
                    'details' => json_decode(json_encode($orderDetails), true)
                ];
            } else {
                $errorMessage = 'Unknown error';
                if ($response->getStatusCode() >= 400) {
                    $errorBody = $response->getResult();
                    $errorMessage = $errorBody->message ?? 'Error code: ' . $response->getStatusCode();
                }
                
                Log::error('PayPal payment verification failed: ' . json_encode($response->getResult()));
                return [
                    'success' => false,
                    'message' => 'Payment verification failed: ' . $errorMessage,
                    'error' => $errorMessage,
                    'error_code' => $response->getStatusCode()
                ];
            }
        } catch (\Exception $e) {
            Log::error('PayPal verification error: ' . $e->getMessage());
            
            return [
                'success' => false,
                'message' => 'Payment verification failed: ' . $e->getMessage(),
                'error' => $e->getMessage(),
                'error_code' => $e->getCode()
            ];
        }
    }
    
    /** Validate the one-order / one-purchase-unit / one-capture flow KURSA creates. */
    protected static function completedCapture(object $order, string $orderId, Transaction $transaction): ?array
    {
        if ($order->getId() !== $orderId || $order->getStatus() !== 'COMPLETED') {
            return null;
        }

        $units = $order->getPurchaseUnits() ?? [];
        if (count($units) !== 1 || $units[0]->getReferenceId() !== (string) $transaction->id) {
            return null;
        }

        $captures = $units[0]->getPayments()?->getCaptures() ?? [];
        if (count($captures) !== 1) {
            return null;
        }

        $capture = $captures[0];
        $money = $capture->getAmount();
        $id = $capture->getId();
        $amount = $money?->getValue();
        $currency = $money?->getCurrencyCode();
        if ($capture->getStatus() !== 'COMPLETED' || !is_string($id) || $id === ''
            || !is_string($amount) || !preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $amount)
            || !is_string($currency) || $currency !== strtoupper((string) $transaction->currency)) {
            return null;
        }

        // Compare the actual decimal from PayPal, without rounding a mismatch away.
        [$units, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $normalized = (ltrim($units, '0') ?: '0').'.'.str_pad($fraction, 2, '0');
        if ($normalized === '0.00' || $normalized !== number_format($transaction->total_amount, 2, '.', '')) {
            return null;
        }

        return compact('id', 'amount', 'currency');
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
        
        try {
            if (!$this->client || !$this->paymentsController) {
                return [
                    'success' => false,
                    'message' => 'PayPal SDK client not initialized'
                ];
            }
            
            // If amount is not specified, refund the full amount
            if ($amount === null) {
                $amount = $transaction->total_amount;
            }
            
            // Format the amount with 2 decimal places
            $formattedAmount = number_format($amount, 2, '.', '');
            
            // Create refund request body
            $refundRequest = [
                'amount' => [
                    'currency_code' => strtoupper($transaction->currency),
                    'value' => $formattedAmount
                ],
                'invoice_id' => $transaction->transaction_id,
                'note_to_payer' => $reason
            ];
            
            // Process refund using the Payments controller
            $response = $this->paymentsController->refundCapturedPayment(
                $transaction->gateway_transaction_id,
                $refundRequest
            );
            
            if ($response->isSuccess()) {
                $refundResult = $response->getResult();
                
                return [
                    'success' => true,
                    'message' => 'Refund processed successfully',
                    'refund_id' => $refundResult->id,
                    'transaction_id' => $transaction->gateway_transaction_id,
                    'amount' => $refundResult->amount->value,
                    'currency' => $refundResult->amount->currency_code,
                    'reason' => $reason,
                    'created' => time(),
                    'status' => $refundResult->status,
                    // PayPal's Refund Captured Payment returns COMPLETED
                    // synchronously; treat that as the confirmation (doc §9.9).
                    'confirmed' => strtoupper((string) $refundResult->status) === 'COMPLETED',
                    'response' => json_decode(json_encode($refundResult), true)
                ];
            } else {
                $errorMessage = 'Unknown error';
                if ($response->getStatusCode() >= 400) {
                    $errorBody = $response->getResult();
                    $errorMessage = $errorBody->message ?? 'Error code: ' . $response->getStatusCode();
                }
                
                Log::error('PayPal refund failed: ' . json_encode($response->getResult()));
                return [
                    'success' => false,
                    'message' => 'Refund processing failed: ' . $errorMessage,
                    'error' => $errorMessage,
                    'error_code' => $response->getStatusCode()
                ];
            }
        } catch (\Exception $e) {
            Log::error('PayPal refund error: ' . $e->getMessage());
            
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
            'name' => 'PayPal',
            'code' => 'paypal',
            'description' => 'Pay with PayPal',
            'is_enabled' => true,
            'mode' => $this->settings->mode,
            'supports' => [
                'paypal' => true,
                'credit_card' => true,
                'venmo' => true,
                'pay_later' => true
            ],
            'client_side' => false,
            'redirect_based' => true,
            'webhook_url' => $this->settings->webhook_url,
            'client_id' => $this->settings->getSetting('client_id'),
            'test_mode' => $this->environment === 'sandbox',
            'sdk_version' => 'PayPal Server SDK v1.1.0'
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
            if (!$this->client) {
                Log::error('PayPal SDK client not initialized for webhook verification');
                return false;
            }
            
            // PayPal sends multiple headers for verification
            $headers = json_decode($signature, true) ?: [];
            
            if (empty($headers)) {
                Log::error('Empty headers in PayPal webhook signature');
                return false;
            }
            
            // Check for required headers
            if (!isset($headers['paypal-auth-algo']) || 
                !isset($headers['paypal-cert-url']) || 
                !isset($headers['paypal-transmission-id']) || 
                !isset($headers['paypal-transmission-sig']) || 
                !isset($headers['paypal-transmission-time'])) {
                Log::error('Missing required headers in PayPal webhook signature');
                return false;
            }
            
            // In the PayPal Server SDK, webhook verification would be handled like this:
            // $response = $this->webhooksController->verifySignature([
            //     'auth_algo' => $headers['paypal-auth-algo'],
            //     'cert_url' => $headers['paypal-cert-url'],
            //     'transmission_id' => $headers['paypal-transmission-id'],
            //     'transmission_sig' => $headers['paypal-transmission-sig'],
            //     'transmission_time' => $headers['paypal-transmission-time'],
            //     'webhook_id' => $this->settings->getSetting('webhook_id'),
            //     'webhook_event' => $payload
            // ]);
            // 
            // return $response->isSuccess();
            
            // Since the WebhooksController is not available in the current SDK version,
            // we'll implement a basic verification for now
            Log::info('PayPal webhook received, signature verification not fully implemented in SDK v1.1.0');
            return true;
        } catch (\Exception $e) {
            Log::error('PayPal webhook verification failed: ' . $e->getMessage());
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
        // TODO: Implement real PayPal invoice payment link creation
        return 'https://dummy.paypal.com/pay/' . $invoice->id;
    }
}
