<?php

namespace App\Services\Templates;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class HttpVerifiedMarketplaceTemplateAccess implements VerifiedMarketplaceTemplateAccess
{
    public function findFor(int $buyerId, int $templateId): ?VerifiedMarketplaceTemplatePurchase
    {
        $base = config('payments.marketplace.entitlements_url');
        $secret = config('payments.marketplace.transport_secret');
        if ($buyerId < 1 || $templateId < 1
            || ! app()->environment('staging', 'testing')
            || config('payments.marketplace.enable_staging_collection') !== true
            || ! is_string($secret) || strlen($secret) < 32
            || ! is_string($base) || ! preg_match('~\Ahttps://[a-zA-Z0-9.-]+(?::443)?/?\z~D', $base)) {
            return null;
        }

        try {
            $response = Http::acceptJson()->asJson()->withToken($secret)
                ->connectTimeout(4)->timeout(10)->withOptions(['allow_redirects' => false])
                ->post(rtrim($base, '/').'/api/internal/marketplace/verified-entitlement', [
                    'buyer_id' => $buyerId, 'template_id' => $templateId,
                ]);
        } catch (ConnectionException) {
            return null;
        }

        $proof = $response->successful() ? $response->json() : null;
        if (! is_array($proof)
            || ($proof['buyer_id'] ?? null) !== $buyerId
            || ($proof['template_id'] ?? null) !== $templateId
            || ($proof['source_academy_id'] ?? null) !== 15
            || ! is_string($proof['receipt_id'] ?? null) || ! Str::isUuid($proof['receipt_id'])) {
            return null;
        }

        return new VerifiedMarketplaceTemplatePurchase($proof['receipt_id'], $buyerId, $templateId, 15);
    }
}
