<?php

namespace App\Services\Payments;

use App\Models\Environment;
use App\Models\PaymentGatewaySetting;
use App\Services\EnvironmentPaymentConfigService;

/**
 * Staging preflight for the future Marketplace collection adapter.
 * Does not start a session, authenticate a provider response, or mark an order paid.
 */
final class BootCampsMarketplaceCollection
{
    private const OWNER_ENVIRONMENT_ID = 15;

    public function __construct(
        private readonly PaymentGatewayResolver $gateways,
        private readonly EnvironmentPaymentConfigService $paymentConfig,
    ) {}

    /** @return array{gateway_id: int, code: 'taramoney', mode: 'sandbox'}|null */
    public function discover(): ?array
    {
        $gateway = $this->sandboxGateway();

        return $gateway ? ['gateway_id' => (int) $gateway->getKey(), 'code' => 'taramoney', 'mode' => 'sandbox'] : null;
    }

    /** @internal Server-side collection only; never serialize this model. */
    public function sandboxGateway(): ?PaymentGatewaySetting
    {
        $owner = self::OWNER_ENVIRONMENT_ID;
        if (! $this->enabled() || ! Environment::query()->whereKey($owner)->where('is_active', true)->exists()) {
            return null;
        }

        // The general resolver falls back to the tenant on unresolved central
        // configuration. That fallback is not acceptable for a merchant decision.
        if ($this->paymentConfig->isCentralized($owner) && $this->paymentConfig->getCentralizedEnvironmentId() !== $owner) {
            return null;
        }

        if ($this->gateways->effectiveEnvironmentId($owner) !== $owner) {
            return null;
        }

        $gateway = $this->gateways->forCode('taramoney', $owner);

        if (! $gateway || $gateway->trashed() || (int) $gateway->environment_id !== $owner || $gateway->mode !== 'sandbox') {
            return null;
        }

        $settings = $gateway->settings;

        // Tara's existing adapter falls back to normal keys if either test
        // credential is missing. Do not advertise that configuration as sandbox.
        if (! is_array($settings)
            || ($settings['test_mode'] ?? null) !== true
            || ! self::nonemptyString($settings['test_api_key'] ?? null)
            || ! self::nonemptyString($settings['test_business_id'] ?? null)) {
            return null;
        }

        return $gateway;
    }

    /**
     * Compare a persisted attempt with canonical facts from an independently
     * authenticated provider lookup. Never pass a raw callback or browser input.
     * A match is a precondition, not provider authentication or a payment write.
     *
     * @param  array<string, mixed>  $attempt
     * @param  array<string, mixed>  $verifiedReceipt
     */
    public function matchesCapturedReceipt(array $attempt, array $verifiedReceipt): bool
    {
        if (! $this->enabled() || ($verifiedReceipt['status'] ?? null) !== 'captured') {
            return false;
        }

        foreach (['attempt_id', 'merchant_id', 'provider_reference'] as $field) {
            if (! self::nonemptyString($attempt[$field] ?? null)) {
                return false;
            }
        }

        foreach (['gateway_id', 'amount_minor'] as $field) {
            if (! is_int($attempt[$field] ?? null) || $attempt[$field] < 1) {
                return false;
            }
        }

        $currency = $attempt['currency'] ?? null;
        if (! is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            return false;
        }

        foreach (['attempt_id', 'gateway_id', 'merchant_id', 'provider_reference', 'amount_minor', 'currency'] as $field) {
            if (($verifiedReceipt[$field] ?? null) !== $attempt[$field]) {
                return false;
            }
        }

        return true;
    }

    private function enabled(): bool
    {
        return app()->environment('staging', 'testing')
            && config('payments.marketplace.enable_staging_collection') === true;
    }

    private static function nonemptyString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
