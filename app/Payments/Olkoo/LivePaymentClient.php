<?php

namespace App\Payments\Olkoo;

interface LivePaymentClient
{
    public function ready(): bool;

    /** @return array{reference:string,state:string}|null Null means the result is not yet known. */
    public function start(string $orderId, int $amountXaf, string $consentReference, string $phoneDigits, ?int $space = null): ?array;

    /** @return array{reference:string,state:string}|null */
    public function read(string $orderId, ?string $reference, ?int $space = null): ?array;
}
