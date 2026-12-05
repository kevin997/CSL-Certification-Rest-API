<?php

namespace App\Payments\Olkoo;

use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class LiveCheckout
{
    public const CODE = 'olkoo_pay';

    public function __construct(private readonly LivePaymentClient $rail) {}

    /** Access has already been authorized by the existing storefront/sales form order handler. */
    public function start(Order $order, PaymentGatewaySetting $chosen, array $selection): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('LIVE initiation requires an independent committed order reservation');
        }
        if (! $this->available($chosen, (int) $order->environment_id)) {
            return ['success' => false, 'message' => 'Olkoo Pay is not available for this space.'];
        }
        $digits = $selection['olkoo_payer_phone'] ?? null;
        $displayed = $selection['olkoo_amount_xaf'] ?? null;
        if (($selection['olkoo_confirmed'] ?? null) !== true || ! is_int($displayed) || ! is_string($digits)
            || preg_match('/^2376[0-9]{8}$/D', $digits) !== 1) {
            return ['success' => false, 'message' => 'Confirm the amount and enter a Cameroon MTN Mobile Money number.'];
        }

        $environment = (int) $order->environment_id;
        $binding = self::binding($environment);
        if ($binding === null) {
            return ['success' => false, 'message' => 'The merchant connection is unavailable.'];
        }
        $scope = ['environment_id' => $environment, 'business_id' => $binding['business'], 'application_id' => $binding['app']];
        $intent = DB::transaction(function () use ($order, $chosen, $scope, $displayed) {
            $current = Order::withoutGlobalScopes()->whereKey($order->id)->whereNull('deleted_at')
                ->where('environment_id', $scope['environment_id'])->where('user_id', $order->user_id)
                ->whereIn('type', [Order::TYPE_SALES_FORM, Order::TYPE_STOREFRONT])->lockForUpdate()->first();
            if ($current === null || $current->status !== Order::STATUS_PENDING) {
                return null;
            }
            $existing = DB::table('olkoo_pay_live_intents')->where('order_id', $current->id)->first();
            if ($existing !== null) {
                return (int) $existing->environment_id === $scope['environment_id'] && (int) $existing->amount_minor === $displayed
                    && $existing->business_id === $scope['business_id'] && $existing->application_id === $scope['application_id']
                    && $current->payment_method === self::CODE
                    && $current->currency === $existing->source_currency
                    && LiveQuote::minor($current->getRawOriginal('total_amount'), $existing->source_currency) === (int) $existing->source_amount_minor
                    ? $existing : null;
            }
            if (! LiveOfferScope::allows($current, $scope['business_id'], $scope['application_id'])) {
                return null;
            }
            $quote = LiveQuote::forOrder($current);
            if ($quote === null || $quote['amount_xaf'] !== $displayed) {
                return null;
            }
            $original = LiveQuote::majorString($quote['source_minor'], $quote['source_currency']);
            // An existing payment at a different provider must be reconciled first.
            if (Transaction::withoutGlobalScopes()->where('order_id', $current->id)->exists()) {
                return null;
            }
            if (! CheckoutRailClaim::claim($current, self::CODE)) {
                return null;
            }
            // Pin the rail as part of the same commit that records the exact order total.
            $current->payment_method = self::CODE;
            $current->save();
            $transaction = Transaction::create([
                'transaction_id' => 'TXN_'.Str::uuid(), 'order_id' => $current->id,
                'environment_id' => $scope['environment_id'], 'merchant_environment_id' => $scope['environment_id'],
                'gateway_account_environment_id' => $scope['environment_id'], 'payment_gateway_setting_id' => $chosen->id,
                'purpose' => Transaction::PURPOSE_COURSE_SALE, 'source_type' => 'order', 'source_id' => $current->id,
                'customer_id' => $current->user_id, 'customer_name' => $current->billing_name ?: 'Learner',
                'customer_email' => $current->billing_email, 'status' => Transaction::STATUS_PENDING,
                'payment_method' => self::CODE, 'currency' => $quote['source_currency'], 'expected_currency' => $quote['source_currency'],
                'expected_amount' => $original, 'amount' => $original, 'total_amount' => $original,
                'target_currency' => 'XAF', 'converted_amount' => $displayed,
                'source_currency' => $quote['source_currency'], 'original_amount' => $original,
                'conversion_provider' => $quote['rate_milli'] === null ? null : 'Olkoo Pay merchant rate',
                'exchange_rate' => $quote['rate_milli'] === null ? null : $quote['rate_milli'] / 1000,
                'platform_fee_amount' => 0,
            ]);
            DB::table('olkoo_pay_live_intents')->insert($scope + [
                'order_id' => $current->id, 'transaction_id' => $transaction->id,
                'consent_reference' => (string) Str::uuid(), 'amount_minor' => $displayed, 'currency' => 'XAF',
                'source_amount_minor' => $quote['source_minor'], 'source_currency' => $quote['source_currency'],
                'fx_rate_milli' => $quote['rate_milli'],
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return DB::table('olkoo_pay_live_intents')->where('order_id', $current->id)->first();
        }, 3);
        if ($intent === null) {
            return ['success' => false, 'message' => 'This order or amount changed, or another payment is already in progress.'];
        }

        // For an existing reference, use readback only. When a prior response was lost,
        // the same immutable consent ID reaches the provider service's idempotency check.
        $result = $intent->deposit_reference === null
            ? $this->rail->start((string) $order->id, $displayed, $intent->consent_reference, $digits, $environment)
            : $this->rail->read((string) $order->id, $intent->deposit_reference, $environment);
        if (is_array($result)) {
            $this->rememberReference($order, $intent->consent_reference, $result['reference']);
        }

        // Provider status here is not fulfillment. The verified webhook completes the order.
        $receipt = DB::table('olkoo_pay_live_receipts')->where('order_id', $order->id)->first(['outcome']);

        return ['success' => true, 'payment_type' => self::CODE, 'payment_state' => $receipt?->outcome ?? 'checking'];
    }

    public function available(PaymentGatewaySetting $setting, int $environment): bool
    {
        return (int) $setting->environment_id === $environment && $setting->code === self::CODE
            && $setting->mode === 'live' && (bool) $setting->status && $this->configured($environment);
    }

    public function configured(int $environment): bool
    {
        if (config('olkoo-pay-live.checkout_enabled') !== true || ! $this->rail->ready()) {
            return false;
        }
        $linked = config('olkoo-pay-live.linked_spaces') === true;
        $secret = base64_decode((string) config($linked ? 'olkoo-pay-live.kursa_relay_key_base64'
            : 'olkoo-pay-live.webhook_secret_base64'), true);

        return $environment > 0 && self::binding($environment) !== null
            && (! $linked || (bool) (app(MerchantConnectionService::class)->connection($environment)?->checkout_ready))
            && (int) config('olkoo-pay-live.minimum_xaf') > 0
            && (int) config('olkoo-pay-live.maximum_xaf') >= (int) config('olkoo-pay-live.minimum_xaf')
            && config('olkoo-pay-live.webhook_enabled') === true && is_string($secret) && strlen($secret) === 32
            && ($linked || (int) config('olkoo-pay-live.webhook_key_version') > 0);
    }

    public static function binding(int $environment): ?array
    {
        if (config('olkoo-pay-live.linked_spaces') === true) {
            $connection = app(MerchantConnectionService::class)->connection($environment);
            $business = $connection?->business_id;
            $app = $connection?->app_id;
        } elseif ((int) config('olkoo-pay-live.environment_id') === $environment) {
            $business = config('olkoo-pay-live.business_id');
            $app = config('olkoo-pay-live.application_id');
        } else {
            return null;
        }

        return Str::isUuid((string) $business) && Str::isUuid((string) $app) ? ['business' => $business, 'app' => $app] : null;
    }

    /** The order controller verifies the learner/guest scope first. No provider calls on status reads. */
    public static function status(Order $order): ?string
    {
        if ($order->payment_method !== self::CODE) {
            return null;
        }
        $intent = DB::table('olkoo_pay_live_intents')->where([
            'order_id' => $order->id, 'environment_id' => $order->environment_id,
        ])->first(['order_id']);

        return $intent === null ? null : (DB::table('olkoo_pay_live_receipts')->where('order_id', $intent->order_id)
            ->value('outcome') ?? 'checking');
    }

    private function rememberReference(Order $order, string $consent, string $reference): void
    {
        if (! Str::isUuid($reference)) {
            return;
        }
        DB::transaction(function () use ($order, $consent, $reference): void {
            $intent = DB::table('olkoo_pay_live_intents')->where([
                'order_id' => $order->id, 'environment_id' => $order->environment_id, 'consent_reference' => $consent,
            ])->lockForUpdate()->first();
            if ($intent === null || $intent->deposit_reference !== null) {
                return;
            }
            $transaction = Transaction::withoutGlobalScopes()->whereKey($intent->transaction_id)
                ->whereNull('deleted_at')->where('environment_id', $order->environment_id)
                ->where('payment_method', self::CODE)->where('order_id', $order->id)->lockForUpdate()->first();
            if ($transaction === null || ($transaction->gateway_transaction_id !== null && $transaction->gateway_transaction_id !== $reference)) {
                return;
            }
            DB::table('olkoo_pay_live_intents')->where('order_id', $order->id)->update([
                'deposit_reference' => $reference, 'updated_at' => now(),
            ]);
            $transaction->gateway_transaction_id = $reference;
            $transaction->save();
        }, 3);
    }

}
