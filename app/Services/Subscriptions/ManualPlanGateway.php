<?php

namespace App\Services\Subscriptions;

use App\Models\PaymentGatewaySetting;

final class ManualPlanGateway
{
    public static function accepts(?PaymentGatewaySetting $gateway, int $space): bool
    {
        return $gateway !== null && $gateway->status && $gateway->code === 'stripe'
            && (int) $gateway->environment_id === $space && $gateway->mode === 'live'
            && ! $gateway->getSetting('test_mode', false)
            && str_starts_with((string) $gateway->getSetting('api_key'), 'sk_live_')
            && str_starts_with((string) $gateway->getSetting('publishable_key'), 'pk_live_')
            && str_starts_with((string) $gateway->getSetting('webhook_secret'), 'whsec_');
    }
}
