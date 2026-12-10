<?php

namespace App\Http\Controllers\Api;

use App\Services\PaymentGateways\FlutterwaveSpaceCheckout;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;

final class FlutterwaveWebhookController
{
    public function __invoke(Request $request, int $environment, FlutterwaveSpaceCheckout $checkout)
    {
        try {
            $status = $checkout->webhook($environment, $request->getContent(), $request->header('verif-hash', ''));
        } catch (ConnectionException) {
            $status = 'unverified';
        }

        return response()->json(['status' => $status], in_array($status, ['duplicate', 'processed', 'ignored'], true) ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
