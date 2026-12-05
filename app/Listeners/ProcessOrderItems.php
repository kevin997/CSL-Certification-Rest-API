<?php

namespace App\Listeners;

use App\Events\OrderCompleted;
use App\Events\OrderCompletedWithReferral;
use App\Mail\DigitalProductDelivery;
use App\Models\AssetDelivery;
use App\Models\Enrollment;
use App\Models\EnvironmentReferral;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductSubscription;
use App\Models\SalesFormSubmission;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ProcessOrderItems implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * Create the event listener.
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(OrderCompleted $event): void
    {
        $order = $event->order;

        // A superseded or otherwise voided attempt must never fulfil: the
        // money went to another order, and fulfilling this one would grant
        // duplicate access and report a second Meta Purchase.
        if (in_array($order->status, [
            Order::STATUS_CANCELLED,
            Order::STATUS_FAILED,
            Order::STATUS_REFUNDED,
            Order::STATUS_PARTIALLY_REFUNDED,
        ], true)) {
            Log::warning('Ignoring OrderCompleted for a voided order', [
                'order_id' => $order->id,
                'status' => $order->status,
            ]);

            return;
        }

        $order->loadMissing(['user']);
        $wasAlreadyCompleted = $order->status === Order::STATUS_COMPLETED;

        if ($order->type === Order::TYPE_SUBSCRIPTION_PRODUCT) {
            DB::transaction(function () use ($order): void {
                $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                if ($locked->type !== Order::TYPE_SUBSCRIPTION_PRODUCT || in_array($locked->status, [
                    Order::STATUS_CANCELLED, Order::STATUS_FAILED, Order::STATUS_REFUNDED, Order::STATUS_PARTIALLY_REFUNDED,
                ], true)) {
                    return;
                }

                // Serialize renewals across different paid orders for the same buyer.
                // This also protects the first purchase, before a subscription row exists.
                if (DB::table('users')->where('id', $locked->user_id)->lockForUpdate()->first(['id']) === null) {
                    throw new \RuntimeException('Subscription order has no buyer');
                }

                $subscriptionItems = DB::table('order_items')->where('order_id', $locked->id)
                    ->whereNull('deleted_at')->where('is_subscription', true)->orderBy('id')->lockForUpdate()->get();
                $this->processSubscriptionProductOrder($locked, $subscriptionItems);
                $locked->status = Order::STATUS_COMPLETED;
                $locked->save();

                if ($locked->sales_form_submission_id && ! Order::withoutGlobalScopes()
                    ->where('sales_form_submission_id', $locked->sales_form_submission_id)
                    ->where('status', '!=', Order::STATUS_COMPLETED)->exists()) {
                    SalesFormSubmission::withoutGlobalScopes()->whereKey($locked->sales_form_submission_id)
                        ->where('environment_id', $locked->environment_id)->where('user_id', $locked->user_id)
                        ->where('status', SalesFormSubmission::STATUS_PENDING)
                        ->update(['status' => SalesFormSubmission::STATUS_COMPLETED]);
                }
            }, 3);

            return;
        }

        // set order status as completed
        $order->status = Order::STATUS_COMPLETED;
        $order->save();

        if ($order->sales_form_submission_id
            && ! Order::withoutGlobalScopes()
                ->where('sales_form_submission_id', $order->sales_form_submission_id)
                ->where('status', '!=', Order::STATUS_COMPLETED)
                ->exists()) {
            SalesFormSubmission::withoutGlobalScopes()
                ->whereKey($order->sales_form_submission_id)
                ->where('status', SalesFormSubmission::STATUS_PENDING)
                ->update(['status' => SalesFormSubmission::STATUS_COMPLETED]);
        }

        if (! $wasAlreadyCompleted && $order->referral_id) {
            $referral = EnvironmentReferral::find($order->referral_id);
            if ($referral) {
                event(new OrderCompletedWithReferral($order, $referral));
            }
        }

        // Get the order items
        $orderItems = DB::table('order_items')->where('order_id', $order->id)->get();

        foreach ($orderItems as $item) {
            $product = Product::find($item->product_id);

            if (! $product) {
                Log::warning("Product not found for order item {$item->id}");

                continue;
            }

            // Handle course enrollments if the product contains courses
            // Ensure we're passing a single Product model, not a collection
            if ($product instanceof Product) {
                $this->processProductCourses($product, $order);
            } else {
                Log::error("Expected single Product model for order item {$item->id}, got ".get_class($product));
            }

            // Handle digital product fulfillment if product requires it
            if ($product->requiresFulfillment()) {
                $this->processProductAssets($product, $order, $item);
            }

            // Handle subscriptions if the product is a subscription
            if ($product->is_subscription) {
                // $this->processSubscription($product, $order);
            }
        }
    }

    private function processSubscriptionProductOrder(Order $order, $subscriptionItems): void
    {
        if ($subscriptionItems->isEmpty()) {
            throw new \RuntimeException('Subscription order has no live subscription items');
        }

        foreach ($subscriptionItems as $item) {
            if (! empty($item->subscription_id)) {
                continue;
            }

            $product = Product::withoutGlobalScopes()->whereKey($item->product_id)
                ->where('environment_id', $order->environment_id)->whereNull('deleted_at')->first();

            if (! $product || ! $product->is_subscription) {
                throw new \RuntimeException('Invalid subscription order product');
            }

            $now = now();

            $existing = ProductSubscription::where('environment_id', $order->environment_id)
                ->where('user_id', $order->user_id)
                ->where('product_id', $product->id)
                ->lockForUpdate()->first();

            $isFirst = ! $existing;

            $startsAt = $existing?->starts_at ?? $now;
            $baseStart = $existing?->ends_at && $existing->ends_at->isFuture() ? $existing->ends_at : $now;

            $interval = $product->subscription_interval ?? 'monthly';
            $count = (int) ($product->subscription_interval_count ?? 1);

            $receipt = null;
            if (($item->course_product_plan_id ?? null) !== null || ($item->course_product_plan_terms ?? null) !== null) {
                // Tier checkouts are single-product only. Never grant from an OrderCompleted event alone.
                $terms = json_decode($item->course_product_plan_terms ?? '', true, flags: JSON_THROW_ON_ERROR);
                if (($terms['version'] ?? null) !== 1 || (int) ($terms['plan_id'] ?? 0) !== (int) $item->course_product_plan_id
                    || (int) ($terms['product_id'] ?? 0) !== (int) $product->id || $subscriptionItems->count() !== 1
                    || (int) $item->quantity !== 1 || ($terms['currency'] ?? null) !== $order->currency
                    || ! is_numeric($terms['price'] ?? null) || (float) $terms['price'] <= 0
                    || bccomp((string) $terms['price'], (string) $item->total, 2) !== 0
                    || bccomp((string) $terms['price'], (string) $order->total_amount, 2) !== 0
                    || ! in_array($terms['interval'] ?? null, ['monthly', 'yearly'], true)
                    || ! is_int($terms['interval_count'] ?? null) || ! in_array($terms['interval_count'], range(1, 36), true)) {
                    throw new \RuntimeException('Invalid subscription plan snapshot');
                }
                $receipt = DB::table('transactions')->where('order_id', $order->id)->where('environment_id', $order->environment_id)
                    ->where('status', 'completed')->whereNotNull('verified_at')->whereNotNull('paid_at')
                    ->whereNull('refunded_at')->whereNull('deleted_at')->where('currency', $order->currency)
                    ->where('total_amount', $order->total_amount)->whereNotNull('gateway_transaction_id')
                    ->lockForUpdate()->first();
                if (! $receipt) {
                    throw new \RuntimeException('A matching verified payment is required for a course plan');
                }
                $interval = $terms['interval'];
                $count = $terms['interval_count'];
            }

            $endsAt = $interval === 'yearly'
                ? $baseStart->copy()->addYearsNoOverflow($count)
                : $baseStart->copy()->addMonthsNoOverflow($count);

            $trialEndsAt = $existing?->trial_ends_at;
            if ($isFirst) {
                $trialDays = (int) ($product->trial_days ?? 0);
                if ($trialDays > 0) {
                    $trialEndsAt = $now->copy()->addDays($trialDays);
                }
            }

            $subscription = $existing ?? new ProductSubscription;
            $subscription->fill([
                'environment_id' => $order->environment_id,
                'user_id' => $order->user_id,
                'product_id' => $product->id,
                'status' => 'active',
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'trial_ends_at' => $trialEndsAt,
                'paused_at' => null,
                'canceled_at' => null,
            ])->save();

            if ($receipt !== null) {
                $courseIds = DB::table('product_courses as pc')->join('courses as c', 'c.id', '=', 'pc.course_id')
                    ->where('pc.product_id', $product->id)->where('c.environment_id', $order->environment_id)
                    ->whereNull('c.deleted_at')->distinct()->pluck('c.id');
                if ($courseIds->isEmpty()) {
                    throw new \RuntimeException('Subscription plan has no eligible courses');
                }
                foreach ($courseIds as $courseId) {
                    $identity = ['environment_id' => $order->environment_id, 'user_id' => $order->user_id, 'course_id' => $courseId];
                    if (! DB::table('enrollments')->where($identity)->exists()) {
                        DB::table('enrollments')->insert($identity + ['subscription_only' => true, 'status' => Enrollment::STATUS_ENROLLED,
                            'enrolled_at' => $now, 'progress_percentage' => 0, 'created_at' => $now, 'updated_at' => $now]);
                    }

                    DB::table('paid_course_periods')->insert(['environment_id' => $order->environment_id,
                        'user_id' => $order->user_id, 'course_id' => $courseId, 'transaction_id' => $receipt->id,
                        'product_subscription_id' => $subscription->id, 'order_item_id' => $item->id,
                        'starts_at' => $baseStart, 'ends_at' => $endsAt]);
                }
            }

            DB::table('order_items')
                ->where('id', $item->id)
                ->update([
                    'subscription_id' => $subscription->id,
                    'subscription_status' => $subscription->status,
                ]);
        }
    }

    /**
     * Process courses associated with a product.
     *
     * @param  Product  $product
     * @param  Order  $order
     */
    private function processProductCourses($product, $order): void
    {
        $productCourses = DB::table('product_courses')
            ->where('product_id', $product->id)
            ->get();

        foreach ($productCourses as $productCourse) {
            // Create enrollment if it doesn't exist
            $enrollment = DB::table('enrollments')
                ->where('user_id', $order->user_id)
                ->where('course_id', $productCourse->course_id)
                ->where('environment_id', $order->environment_id)
                ->first();

            if (! $enrollment) {
                Enrollment::create([
                    'user_id' => $order->user_id,
                    'course_id' => $productCourse->course_id,
                    'environment_id' => $order->environment_id,
                    'status' => Enrollment::STATUS_ENROLLED,
                    'progress_percentage' => 0,
                    'last_activity_at' => now(),
                ]);

                Log::info("Created enrollment for user {$order->user_id} in course {$productCourse->course_id}");
            } else {
                // A paid order upgrades preview access without resetting learning progress.
                DB::table('enrollments')
                    ->where('id', $enrollment->id)
                    ->whereNull('deleted_at')
                    ->whereIn('status', [Enrollment::STATUS_ENROLLED, Enrollment::STATUS_IN_PROGRESS, Enrollment::STATUS_COMPLETED])
                    ->where(fn ($q) => $q->where('is_provisional', true)->orWhere('subscription_only', true))
                    ->update(['is_provisional' => false, 'subscription_only' => false, 'updated_at' => now()]);
            }
        }
    }

    /**
     * Process digital assets associated with a product.
     *
     * @param  Product  $product
     * @param  Order  $order
     * @param  \stdClass  $orderItem
     */
    private function processProductAssets($product, $order, $orderItem): void
    {
        // Get active assets for this product
        $assets = $product->productAssets()
            ->active()
            ->orderBy('display_order', 'asc')
            ->get();

        if ($assets->isEmpty()) {
            Log::info("No active assets found for product {$product->id}");

            return;
        }

        $deliveries = collect();

        foreach ($assets as $asset) {
            $delivery = AssetDelivery::firstOrCreate(
                [
                    'order_id' => $order->id,
                    'order_item_id' => $orderItem->id,
                    'product_asset_id' => $asset->id,
                    'user_id' => $order->user_id,
                    'environment_id' => $order->environment_id,
                ],
                [
                    // download_token auto-generated in model boot()
                    // access_granted_at auto-set in model boot()
                    'max_access_count' => 0,
                    'status' => AssetDelivery::STATUS_ACTIVE,
                ]
            );

            $deliveries->push($delivery);

            if ($delivery->wasRecentlyCreated) {
                Log::info("Created asset delivery {$delivery->id} for user {$order->user_id}, asset {$asset->id}");
            } else {
                Log::info("Asset delivery {$delivery->id} already exists for user {$order->user_id}, asset {$asset->id}");
            }
        }

        if ($deliveries->every(fn ($delivery) => ! $delivery->wasRecentlyCreated)) {
            Log::info("Skipping duplicate digital product delivery email for order {$order->id}, product {$product->id}");

            return;
        }

        // Send delivery email with all assets
        try {
            Mail::to($order->user->email)
                ->send(new DigitalProductDelivery($order, $product, $deliveries));

            Log::info("Sent digital product delivery email to {$order->user->email} for order {$order->id}");
        } catch (\Exception $e) {
            Log::error("Failed to send digital product delivery email for order {$order->id}: {$e->getMessage()}");
        }
    }

    /**
     * Process subscription for a product.
     *
     * @param  Product  $product
     * @param  Order  $order
     */
    private function processSubscription($product, $order): void
    {
        // Create or update subscription
        $subscription = DB::table('subscriptions')
            ->where('user_id', $order->user_id)
            ->where('product_id', $product->id)
            ->where('environment_id', $order->environment_id)
            ->first();

        if (! $subscription) {
            // Create new subscription
            DB::table('subscriptions')->insert([
                'user_id' => $order->user_id,
                'product_id' => $product->id,
                'environment_id' => $order->environment_id,
                'status' => 'active',
                'start_date' => now(),
                'end_date' => now()->addDays($product->subscription_duration),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            Log::info("Created subscription for user {$order->user_id} with product {$product->id}");
        } else {
            // Update existing subscription
            DB::table('subscriptions')
                ->where('id', $subscription->id)
                ->update([
                    'status' => 'active',
                    'end_date' => now()->addDays($product->subscription_duration),
                    'updated_at' => now(),
                ]);

            Log::info("Updated subscription {$subscription->id} for user {$order->user_id}");
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(OrderCompleted $event, \Throwable $exception): void
    {
        Log::error("Failed to process order items for order {$event->order->id}: {$exception->getMessage()}");
    }
}
