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
        // Private, unused drafts must not alter an existing product's checkout.
        // An active plan, or one used in an order, must never silently fall back.
        $hasTiers = CourseProductPlan::whereIn('product_id', Product::query()->select('id')
            ->where('environment_id', $space)->whereIn('id', $productIds)->where('is_subscription', true))
            ->where(function ($query) {
                $query->where('active', true)->orWhereExists(function ($items) {
                    $items->selectRaw('1')->from('order_items')
                        ->whereColumn('order_items.course_product_plan_id', 'course_product_plans.id');
                });
            })->exists();

        return ($claimed || $hasTiers) ? response()->json(['success' => false, 'code' => 'subscription_plan_checkout_unavailable',
            'message' => 'Checkout for subscription plans is not available yet.'], 409) : null;
    }
}
