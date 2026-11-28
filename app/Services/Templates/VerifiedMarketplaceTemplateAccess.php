<?php

namespace App\Services\Templates;

/**
 * Implement only at the trusted payment boundary: an authoritative successful
 * merchant/attempt verification matched to an immutable order line, not an
 * order status, a buyer-supplied token, a webhook payload, or PurchasedTemplate.
 *
 * Intentionally unbound until the verified payment bridge owns this lookup.
 */
interface VerifiedMarketplaceTemplateAccess
{
    public function findFor(int $buyerId, int $templateId): ?VerifiedMarketplaceTemplatePurchase;
}
