<?php

namespace App\Http\Controllers\Api;

use App\Services\Payments\BootCampsMarketplaceTaraCheckout;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

final class MarketplaceStagingTaraNotificationController
{
    public function __invoke(Request $request, BootCampsMarketplaceTaraCheckout $checkout): Response
    {
        abort_unless(app()->environment('staging', 'testing')
            && config('payments.marketplace.enable_staging_collection') === true, 404);

        // Like KURSA checkout, notification body fields are never payment
        // evidence. A matching local attempt triggers a server-side read-back.
        $reference = $request->input('productId');
        if (is_string($reference) && preg_match('/\Akursa-marketplace-([0-9a-f-]{36})\z/', $reference, $match)
            && Cache::add('marketplace-tara-notify:'.$match[1], true, 10)) {
            $checkout->readback($match[1]);
        }

        return response()->noContent()->header('Cache-Control', 'no-store');
    }
}
