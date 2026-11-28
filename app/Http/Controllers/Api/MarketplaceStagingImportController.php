<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Services\Templates\HttpVerifiedMarketplaceTemplateAccess;
use App\Services\Templates\ImportVerifiedMarketplaceTemplate;
use App\Support\Tenancy\EnvironmentContext;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MarketplaceStagingImportController
{
    public function __invoke(Request $request, int $templateId, HttpVerifiedMarketplaceTemplateAccess $access): JsonResponse
    {
        abort_unless(app()->environment('staging', 'testing') && config('payments.marketplace.enable_staging_collection') === true, 404);

        $request->validate([
            'buyer_id' => 'prohibited', 'environment_id' => 'prohibited', 'receipt_id' => 'prohibited',
        ]);
        $buyer = $request->user();
        $academy = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE);
        abort_unless($buyer instanceof User && $academy instanceof EnvironmentContext && $academy->resolved(), 403);

        $draft = (new ImportVerifiedMarketplaceTemplate($access))->import($buyer, (int) $academy->environment->id, $templateId);

        $request->attributes->set(MarketplaceStagingCollectionController::MACHINE_RESPONSE, true);

        return response()->json(['template_id' => (int) $draft->id, 'status' => 'draft'])->header('Cache-Control', 'no-store');
    }
}
