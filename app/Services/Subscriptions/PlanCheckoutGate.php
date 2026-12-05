<?php

namespace App\Services\Subscriptions;

use App\Models\CourseProductPlan;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tier selection is preview-only until order snapshots, renewal and entitlement all use the same terms. */
final class PlanCheckoutGate
{
    public static function previewOnly(Request $request, int $space, array $productIds): ?JsonResponse
    {
        $claimed = $request->exists('subscription_plan_id') || collect((array) $request->input('products', []))
            ->contains(fn ($item) => is_array($item) && array_key_exists('subscription_plan_id', $item));
        // Archived tiers still cannot silently fall back to the old product price.
        $hasTiers = CourseProductPlan::whereIn('product_id', Product::query()->select('id')
            ->where('environment_id', $space)->whereIn('id', $productIds)->where('is_subscription', true))->exists();

        return ($claimed || $hasTiers) ? response()->json(['success' => false, 'code' => 'subscription_plan_checkout_unavailable',
            'message' => 'Checkout for subscription plans is not available yet.'], 409) : null;
    }
}
