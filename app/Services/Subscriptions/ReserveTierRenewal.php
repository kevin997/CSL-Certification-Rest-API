<?php

namespace App\Services\Subscriptions;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductSubscription;
use App\Services\Payments\PaymentGatewayResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Reserve only; provider handoff must happen after this transaction and use this order. */
final class ReserveTierRenewal
{
    public function reserve(int $tenant, int $learner, int $subscriptionId, int $expectedPreviousItem, int $gatewayId): Order
    {
        return DB::transaction(function () use ($tenant, $learner, $subscriptionId, $expectedPreviousItem, $gatewayId) {
            $subscription = ProductSubscription::query()->where('environment_id', $tenant)->where('user_id', $learner)
                ->whereKey($subscriptionId)->lockForUpdate()->first();
            abort_unless($subscription, 404);
            $existing = DB::table('tier_renewal_reservations')->where('product_subscription_id', $subscriptionId)
                ->where('previous_order_item_id', $expectedPreviousItem)->value('order_id');
            if ($existing !== null) {
                $order = Order::query()->where('environment_id', $tenant)->where('user_id', $learner)->findOrFail($existing);
                abort_unless((int) $order->payment_method === $gatewayId, 409, 'This renewal is already assigned to another payment method.');

                return $order;
            }

            abort_if(in_array($subscription->status, ['paused', 'cancelled', 'canceled'], true), 409);
            $period = DB::table('paid_course_periods')->where('environment_id', $tenant)->where('user_id', $learner)
                ->where('product_subscription_id', $subscriptionId)
                ->orderByDesc('ends_at')->orderByDesc('order_item_id')->first();
            abort_unless($period && (int) $period->order_item_id === $expectedPreviousItem, 409, 'The paid period changed; refresh your subscription.');

            $item = OrderItem::query()->where('subscription_id', $subscriptionId)->where('product_id', $subscription->product_id)
                ->whereNotNull('course_product_plan_id')->find($expectedPreviousItem);
            $previous = $item ? Order::query()->where('environment_id', $tenant)->where('user_id', $learner)
                ->where('type', Order::TYPE_SUBSCRIPTION_PRODUCT)->where('status', Order::STATUS_COMPLETED)->find($item->order_id) : null;
            abort_unless($previous && DB::table('transactions')->where('id', $period->transaction_id)
                ->where('environment_id', $tenant)->where('order_id', $previous->id)->where('status', 'completed')
                ->whereNotNull('verified_at')->whereNotNull('paid_at')->whereNull('refunded_at')
                ->whereNull('deleted_at')->exists(), 409);

            $terms = json_decode($item->course_product_plan_terms ?? '', true);
            abort_unless(($terms['version'] ?? null) === 1
                && ($terms['plan_id'] ?? null) === (int) $item->course_product_plan_id
                && ($terms['product_id'] ?? null) === (int) $subscription->product_id
                && ($terms['currency'] ?? null) === $previous->currency
                && is_string($terms['price'] ?? null) && preg_match('/^\d{1,12}\.\d{2}$/D', $terms['price'])
                && bccomp($terms['price'], '0.00', 2) > 0 && bccomp($terms['price'], (string) $item->total, 2) === 0
                && in_array($terms['interval'] ?? null, ['monthly', 'yearly'], true)
                && is_int($terms['interval_count'] ?? null) && $terms['interval_count'] >= 1 && $terms['interval_count'] <= 36, 409);

            abort_unless(app(PaymentGatewayResolver::class)->forId($gatewayId, $tenant)?->status, 422, 'Payment method not available.');
            $order = new Order;
            $order->forceFill([
                'environment_id' => $tenant, 'user_id' => $learner, 'order_number' => 'ORD-'.strtoupper(Str::random(16)),
                'status' => Order::STATUS_PENDING, 'type' => Order::TYPE_SUBSCRIPTION_PRODUCT, 'payment_method' => $gatewayId,
                'billing_name' => $previous->billing_name, 'billing_email' => $previous->billing_email,
                'billing_country' => $previous->billing_country, 'phone_number' => $previous->phone_number,
                'currency' => $terms['currency'], 'total_amount' => $terms['price'],
            ])->save();
            $line = new OrderItem;
            $line->forceFill([
                'order_id' => $order->id, 'product_id' => $subscription->product_id, 'quantity' => 1,
                'price' => $terms['price'], 'total' => $terms['price'], 'is_subscription' => true,
                // subscription_id on the order line is the fulfillment marker.
                // The reservation links the pending renewal until a verified receipt.
                'course_product_plan_id' => $terms['plan_id'],
                'course_product_plan_terms' => json_encode($terms, JSON_THROW_ON_ERROR),
            ])->save();
            DB::table('tier_renewal_reservations')->insert([
                'product_subscription_id' => $subscriptionId, 'previous_order_item_id' => $expectedPreviousItem, 'order_id' => $order->id,
            ]);

            return $order;
        });
    }
}
