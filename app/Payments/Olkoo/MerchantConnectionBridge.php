<?php

namespace App\Payments\Olkoo;

interface MerchantConnectionBridge
{
    public function transportReady(): bool;

    public function exchangeConnection(string $assertion, string $code, string $verifier): ?array;
}
