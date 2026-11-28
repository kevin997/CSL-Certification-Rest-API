<?php

namespace App\Services\Templates;

/** Internal projection of a verified receipt and its immutable template line. */
final readonly class VerifiedMarketplaceTemplatePurchase
{
    public function __construct(
        public string $receiptId,
        public int $buyerId,
        public int $templateId,
        public int $sourceAcademyId,
    ) {}
}
