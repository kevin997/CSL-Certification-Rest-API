<?php

namespace App\Services\Payments;

use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Payments\Olkoo\LiveCheckout;
use App\Services\EnvironmentPaymentConfigService;
use Illuminate\Support\Collection;

/** Resolves space-owned checkout gateways and the recorded account for earlier payments. */
class PaymentGatewayResolver
{
    public function __construct(private EnvironmentPaymentConfigService $paymentConfig) {}

    /** The environment that owns the gateways available for new payments. */
    public function effectiveEnvironmentId(int $environmentId): int
    {
        return $this->paymentConfig->getEffectiveEnvironmentId($environmentId);
    }

    /**
     * Resolve a gateway by its primary key, scoped to what `$environmentId` is
     * allowed to use. Returns null when the id belongs to an unrelated
     * environment — callers must treat that as "not available", never as an error.
     */
    public function forId(int|string $id, int $environmentId): ?PaymentGatewaySetting
    {
        return $this->usable($this->query($environmentId)->whereKey($id)->first(), $environmentId);
    }

    public function forCode(string $code, int $environmentId, bool $activeOnly = true): ?PaymentGatewaySetting
    {
        $query = $this->query($environmentId)->where('code', $code);

        if ($activeOnly) {
            $query->where('status', true);
        }

        return $this->usable($query->orderByDesc('is_default')->first(), $environmentId);
    }

    /** @return Collection<int, PaymentGatewaySetting> */
    public function listFor(int $environmentId, bool $activeOnly = true): Collection
    {
        $query = $this->query($environmentId);

        if ($activeOnly) {
            $query->where('status', true);
        }

        return $query->orderBy('sort_order')->get()
            ->filter(fn (PaymentGatewaySetting $row) => $this->usable($row, $environmentId) !== null)->values();
    }

    private function usable(?PaymentGatewaySetting $setting, int $originalEnvironmentId): ?PaymentGatewaySetting
    {
        if ($setting !== null && $setting->code === LiveCheckout::CODE
            && ! app(LiveCheckout::class)->available($setting, $originalEnvironmentId)) {
            return null;
        }

        return $setting;
    }

    /** A transaction records the account that accepted its payment. */
    public function forTransaction(Transaction $transaction): ?PaymentGatewaySetting
    {
        if ($transaction->payment_gateway_setting_id) {
            return PaymentGatewaySetting::withoutGlobalScopes()
                ->whereKey($transaction->payment_gateway_setting_id)
                ->first();
        }

        if (! $transaction->payment_method) {
            return null;
        }

        return $this->forLegacyCode($transaction->payment_method, (int) $transaction->environment_id);
    }

    /** Resolve callbacks already issued before space-owned gateways were required. */
    public function forLegacyCode(string $code, int $environmentId): ?PaymentGatewaySetting
    {
        return PaymentGatewaySetting::withoutGlobalScopes()
            ->where('environment_id', $this->paymentConfig->getLegacyEffectiveEnvironmentId($environmentId))
            ->where('code', $code)
            ->orderByDesc('is_default')
            ->first();
    }

    /** @param array<int, string> $references */
    public function forWebhook(string $code, int $environmentId, array $references, ?int $databaseTransactionId = null): ?PaymentGatewaySetting
    {
        if ($references !== [] || $databaseTransactionId !== null) {
            $transaction = Transaction::withoutGlobalScopes()
                ->where('environment_id', $environmentId)
                ->where('payment_method', $code)
                ->where(function ($query) use ($references, $databaseTransactionId) {
                    $query->whereIn('transaction_id', $references)
                        ->orWhereIn('gateway_transaction_id', $references);

                    if ($databaseTransactionId !== null) {
                        $query->orWhere('id', $databaseTransactionId);
                    }
                })
                ->first();

            if ($transaction) {
                return $this->forTransaction($transaction);
            }
        }

        return $this->forLegacyCode($code, $environmentId);
    }

    private function query(int $environmentId)
    {
        // The explicit environment must also work in callbacks and jobs without a session.
        return PaymentGatewaySetting::withoutGlobalScopes()
            ->where(fn ($q) => $q->where(fn ($standard) => $standard->where('environment_id',
                    $this->effectiveEnvironmentId($environmentId))->where('code', '!=', LiveCheckout::CODE))
                ->orWhere(fn ($live) => $live->where('environment_id', $environmentId)->where('code', LiveCheckout::CODE)));
    }
}
