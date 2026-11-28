<?php

namespace App\Http\Controllers\Api;

use App\Services\Payments\BootCampsMarketplaceTaraCheckout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MarketplaceStagingCollectionController
{
    public const MACHINE_RESPONSE = 'marketplace-machine-response';

    public function __invoke(Request $request, string $operation, BootCampsMarketplaceTaraCheckout $checkout): JsonResponse
    {
        $secret = config('payments.marketplace.transport_secret');
        if (! app()->environment('staging', 'testing')
            || config('payments.marketplace.enable_staging_collection') !== true
            || ! is_string($secret) || strlen($secret) < 32) {
            abort(404);
        }

        $token = $request->bearerToken();
        if (! is_string($token) || ! hash_equals($secret, $token)) {
            abort(401);
        }

        $request->validate([
            'attempt_id' => 'required|string|uuid',
            'amount_minor' => $operation === 'start' ? 'required|integer|min:1|max:10000000' : 'prohibited',
            'currency' => $operation === 'start' ? 'required|in:XAF' : 'prohibited',
        ]);

        if ($operation === 'start' && ! is_int($request->input('amount_minor'))) {
            return response()->json(['status' => 'unavailable'], 422);
        }

        $attempt = $request->string('attempt_id')->value();
        $result = $operation === 'start'
            ? $checkout->start($attempt, $request->input('amount_minor'), 'XAF')
            : $checkout->readback($attempt);

        $request->attributes->set(self::MACHINE_RESPONSE, true);

        return response()->json($result)->header('Cache-Control', 'no-store');
    }
}
