<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAcademyStaff;
use App\Models\CourseProductPlan;
use App\Models\Product;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CourseProductPlanController extends Controller
{
    private function ready(Product $product): bool
    {
        $space = (int) $product->environment_id;
        return config('subscription-checkout.signed_in_tiers') && config('subscription-checkout.stripe_tier_renewals')
            && $product->status === 'active'
            && \App\Services\Subscriptions\ManualPlanGateway::accepts(app(\App\Services\Payments\PaymentGatewayResolver::class)->forCode('stripe', $space), $space)
            && app(\App\Services\Learner\SubscriptionContentEligibility::class)->supportsPlainTextCourseProduct($space, (int) $product->id);
    }

    public function catalog(Request $request, int $environmentId, int $productId)
    {
        $context = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE);
        abort_unless($context?->environment?->isDomainLive() && (int) $context->environment->id === $environmentId, 404);
        $product = Product::query()->where('environment_id', $environmentId)->where('status', 'active')->where('is_subscription', true)->findOrFail($productId);

        $plans = CourseProductPlan::where('product_id', $productId)->where('active', true)->orderBy('id')->get();
        $requiresPlan = $plans->isNotEmpty() || DB::table('order_items')->where('product_id', $productId)
            ->whereNotNull('course_product_plan_id')->exists();
        return response()->json(['data' => ['plans' => $plans, 'requires_plan' => $requiresPlan, 'checkout_enabled' => $plans->isNotEmpty() && $this->ready($product)]])->header('Cache-Control', 'private, no-store');
    }

    private function owned(Request $request, int $productId)
    {
        return Product::query()->where('environment_id', $request->attributes->get(EnsureAcademyStaff::ACADEMY_ID))
            ->where('created_by', $request->user()->id)->where('is_subscription', true)->whereKey($productId);
    }

    public function index(Request $request, int $productId)
    {
        $product = $this->owned($request, $productId)->firstOrFail();

        return response()->json(['data' => ['plans' => CourseProductPlan::where('product_id', $productId)->orderBy('id')->get(), 'checkout_enabled' => $this->ready($product)]]);
    }

    public function save(Request $request, int $productId, ?int $planId = null)
    {
        $input = $request->validate([
            'name' => 'required|string|max:100', 'description' => 'nullable|string|max:500', 'features' => 'sometimes|array|list|max:12', 'features.*' => 'required|string|max:160',
            'price' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999999.99'], 'currency' => 'required|string|size:3|uppercase',
            'interval' => 'required|in:monthly,yearly', 'interval_count' => 'required|integer|min:1|max:36', 'recommended' => 'sometimes|boolean', 'active' => 'required|boolean',
        ]);

        if (! config('subscription-checkout.signed_in_tiers')) {
            // Instructors may prepare plans without publishing or replacing their existing checkout.
            $input['active'] = false;
        }

        return DB::transaction(function () use ($request, $productId, $planId, $input) {
            $product = $this->owned($request, $productId)->lockForUpdate()->firstOrFail();
            abort_unless($product->currency === $input['currency'], 422, 'Plan currency must match product currency.');
            if ($input['active']) {
                abort_unless($this->ready($product), 422, 'Publishing requires a supported live Stripe account and protected course content.');
            }
            $query = CourseProductPlan::where('product_id', $productId);
            $plan = $planId ? (clone $query)->findOrFail($planId) : new CourseProductPlan;
            if (! $planId) {
                abort_if((clone $query)->count() >= 12, 422, 'Plan limit reached.');
            }
            if (! empty($input['recommended'])) {
                (clone $query)->where('recommended', true)->update(['recommended' => false]);
            }
            $plan->product_id = $productId;
            $plan->fill($input + ['features' => [], 'recommended' => false])->save();

            return response()->json(['data' => $plan], $planId ? 200 : 201);
        });
    }
}
