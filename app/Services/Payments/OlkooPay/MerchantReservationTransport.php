<?php

namespace App\Services\Payments\OlkooPay;

interface MerchantReservationTransport
{
    /**
     * Reserve a reference without collecting funds. Authenticate for the exact
     * space and merchant; scope identifiers are not sent in ReserveIntent's body.
     */
    public function reserve(
        int $environmentId,
        string $merchantId,
        string $orderId,
        int $amountMinor,
        string $currency,
    ): string;
}
