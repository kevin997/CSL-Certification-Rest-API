<?php

namespace App\Services\Subscriptions;

use App\Models\CourseProductPlan;
use App\Models\Product;

/** Call within the order transaction so concurrent instructor edits cannot change quoted terms. */
final class SubscriptionTierQuote
{
    public function forPurchase(int $tenantId, int $productId, int $planId, int $learnerId): array
    {
        $product = Product::query()->where('environment_id', $tenantId)->where('status', 'active')
            ->where('is_subscription', true)->whereKey($productId)->lockForUpdate()->first();
        abort_unless($product, 404);
        abort_if((int) $product->created_by === $learnerId, 403, 'Instructors cannot purchase their own courses.');

        $plan = CourseProductPlan::query()->where('product_id', $productId)
            ->where('active', true)->where('currency', $product->currency)
            ->whereKey($planId)->lockForUpdate()->first();
        abort_unless($plan, 404);

        return $plan->termsSnapshot();
    }
}
