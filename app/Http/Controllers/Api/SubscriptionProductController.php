<?php

namespace App\Http\Controllers\Api;

use App\Events\UserCreatedDuringCheckout;
use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductSubscription;
use App\Notifications\OrderCreated;
use App\Services\Commission\CommissionService;
use App\Services\EnvironmentPaymentConfigService;
use App\Services\OrderService;
use App\Services\PaymentGateways\PaymentGatewayFactory;
use App\Services\Payments\PaymentGatewayResolver;
use App\Services\PaymentService;
use App\Services\Tax\TaxZoneService;
use App\Services\TelegramService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class SubscriptionProductController extends Controller
{
    private function makePaymentService(): PaymentService
    {
        $orderService = app()->make(OrderService::class);
        $gatewayFactory = app()->make(PaymentGatewayFactory::class);
        $commissionService = app()->make(CommissionService::class);
        $taxZoneService = app()->make(TaxZoneService::class);
        $environmentPaymentConfigService = app()->make(EnvironmentPaymentConfigService::class);

        return new PaymentService($orderService, $gatewayFactory, $commissionService, $taxZoneService, $environmentPaymentConfigService);
    }

    private function buildPaymentResponseData(array $result): array
    {
        $data = [];

        $type = $result['type'] ?? null;
        $value = $result['value'] ?? null;

        if ($type === 'client_secret') {
            $data['payment_type'] = 'stripe';
            $data['client_secret'] = $value;
            $data['publishable_key'] = $result['publishable_key'] ?? null;

            return $data;
        }

        if ($type === 'checkout_url') {
            $data['payment_type'] = 'paypal';
            $data['redirect_url'] = $value;

            return $data;
        }

        if ($type === 'payment_url') {
            $data['payment_type'] = $result['payment_type'] ?? 'lygos';
            $data['redirect_url'] = $value;

            return $data;
        }

        if ($type === 'redirect_url') {
            $data['payment_type'] = 'taramoney';
            $data['redirect_url'] = $result['redirect_url'] ?? $result['general_link'] ?? $value;
            $data['general_link'] = $result['general_link'] ?? null;

            return $data;
        }

        if ($type === 'payment_links') {
            $data['payment_type'] = 'taramoney';
            if (! empty($result['general_link'])) {
                $data['redirect_url'] = $result['general_link'];
                $data['general_link'] = $result['general_link'];
            } else {
                $data['payment_links'] = $result['payment_links'] ?? [];
                $data['whatsapp_link'] = $result['whatsapp_link'] ?? null;
                $data['telegram_link'] = $result['telegram_link'] ?? null;
                $data['dikalo_link'] = $result['dikalo_link'] ?? null;
                $data['sms_link'] = $result['sms_link'] ?? null;
            }

            return $data;
        }

        $data['payment_type'] = 'standard';

        return $data;
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $environmentId = session('current_environment_id');

        $query = ProductSubscription::with(['product', 'environment'])
            ->where('user_id', $user->id)
            ->orderByDesc('created_at');

        if ($environmentId) {
            $query->where('environment_id', $environmentId);
        }

        $subscriptions = $query->paginate((int) $request->input('per_page', 10));

        return response()->json([
            'success' => true,
            'data' => [
                'subscriptions' => $subscriptions,
            ],
        ]);
    }

    public function userSubscriptions(Request $request, int $userId): JsonResponse
    {
        $actor = $request->user();
        if (! $actor) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $environmentId = session('current_environment_id');

        // Staff of this academy, not any teacher: a teacher who is only a
        // learner here must not list other people's subscriptions.
        if (! $actor->isStaffIn($environmentId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $query = ProductSubscription::with(['product', 'environment'])
            ->where('user_id', $userId)
            ->orderByDesc('created_at');

        if ($environmentId) {
            $query->where('environment_id', $environmentId);
        }

        $subscriptions = $query->paginate((int) $request->input('per_page', 10));

        return response()->json([
            'success' => true,
            'data' => [
                'subscriptions' => $subscriptions,
            ],
        ]);
    }

    public function show(Request $request, int $subscriptionId): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $environmentId = session('current_environment_id');

        $query = ProductSubscription::with(['product', 'environment'])
            ->where('id', $subscriptionId)
            ->where('user_id', $user->id);

        if ($environmentId) {
            $query->where('environment_id', $environmentId);
        }

        $subscription = $query->first();

        if (! $subscription) {
            return response()->json(['message' => 'Subscription not found'], 404);
        }

        $latestRenewalOrderQuery = Order::query()
            ->where('user_id', $user->id)
            ->where('type', Order::TYPE_SUBSCRIPTION_PRODUCT)
            ->whereHas('items', function ($q) use ($subscriptionId) {
                $q->where('subscription_id', $subscriptionId);
            })
            ->orderByDesc('created_at');

        if ($environmentId) {
            $latestRenewalOrderQuery->where('environment_id', $environmentId);
        }

        $latestRenewalOrder = $latestRenewalOrderQuery->first();
        if ($latestRenewalOrder) {
            $subscription->setAttribute('latest_renewal_order', [
                'id' => $latestRenewalOrder->id,
                'status' => $latestRenewalOrder->status,
                'payment_method' => $latestRenewalOrder->payment_method,
                'created_at' => $latestRenewalOrder->created_at,
            ]);
        } else {
            $subscription->setAttribute('latest_renewal_order', null);
        }

        if (OrderItem::query()->where('subscription_id', $subscription->id)->whereNotNull('course_product_plan_id')->exists()) {
            $subscription->setAttribute('tier_renewal', $this->tierRenewalQuote($request, $subscription));
        }

        return response()->json([
            'success' => true,
            'data' => [
                'subscription' => $subscription,
            ],
        ]);
    }

    /** Show only the immutable terms of the buyer's most recent settled paid period. */
    private function tierRenewalQuote(Request $request, ProductSubscription $subscription): array
    {
        $space = (int) $subscription->environment_id;
        $tenant = $request->attributes->get(\App\Support\Tenancy\EnvironmentResolver::REQUEST_ATTRIBUTE)?->environment;
        abort_unless($tenant?->isDomainLive() && (int) $tenant->id === $space, 404);
        $unavailable = ['state'=>'unavailable'];
        if (! config('subscription-checkout.signed_in_tiers') || ! config('subscription-checkout.stripe_tier_renewals')
            || in_array($subscription->status, ['paused', 'cancelled', 'canceled'], true)) {
            return $unavailable;
        }

        $period = DB::table('paid_course_periods as pp')
            ->join('order_items as i', 'i.id', '=', 'pp.order_item_id')
            ->join('orders as o', 'o.id', '=', 'i.order_id')
            ->join('transactions as t', 't.id', '=', 'pp.transaction_id')
            ->where('pp.environment_id', $space)->where('pp.user_id', $subscription->user_id)
            ->where('pp.product_subscription_id', $subscription->id)
            ->where('i.subscription_id', $subscription->id)->where('i.product_id', $subscription->product_id)
            ->where('o.environment_id', $space)->where('o.user_id', $subscription->user_id)
            ->where('t.environment_id', $space)->whereColumn('t.order_id', 'o.id')
            ->whereNull('o.deleted_at')->whereNull('i.deleted_at')->whereNull('t.deleted_at')
            ->where('o.status', Order::STATUS_COMPLETED)->where('t.status', 'completed')
            ->whereNotNull('t.verified_at')->whereNotNull('t.paid_at')->whereNull('t.refunded_at')
            ->whereNotNull('i.course_product_plan_id')
            ->orderByDesc('pp.ends_at')->orderByDesc('pp.order_item_id')
            ->first(['pp.order_item_id', 'i.course_product_plan_terms', 'i.total', 'o.currency']);
        if (! $period) {
            return $unavailable;
        }

        $terms = json_decode($period->course_product_plan_terms ?? '', true);
        if (! is_array($terms) || ! \App\Services\Subscriptions\SubscriptionChargeTerms::matches($terms, $period->total, $period->currency)) {
            return $unavailable;
        }
        $attempt = DB::table('tier_renewal_reservations as r')->join('orders as o', 'o.id', '=', 'r.order_id')
            ->where('r.product_subscription_id', $subscription->id)->where('r.previous_order_item_id', $period->order_item_id)
            ->where('o.environment_id', $space)->where('o.user_id', $subscription->user_id)
            ->whereNull('o.deleted_at')->whereIn('o.status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->first(['o.id']);
        if ($attempt) {
            return ['state'=>'pending', 'order_id'=>(string) $attempt->id];
        }

        $gateways = app(PaymentGatewayResolver::class)->listFor($space)
            ->filter(fn ($gateway) => \App\Services\Subscriptions\ManualPlanGateway::accepts($gateway, $space))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        if (! $gateways || ! app(\App\Services\Learner\SubscriptionContentEligibility::class)
            ->supportsPlainTextCourseProduct($space, (int) $subscription->product_id)) {
            return $unavailable;
        }

        return ['state'=>'available', 'previous_order_item_id'=>(int) $period->order_item_id, 'price'=>$terms['price'],
            'currency'=>$terms['currency'], 'gateway_ids'=>$gateways];
    }

    public function subscribe(Request $request, string $environmentId): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $environment = Environment::find($environmentId);

        if (! $environment) {
            return response()->json(['message' => 'Environment not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone_number' => 'nullable|string|max:20',
            'products' => 'required|array|min:1',
            'products.*.id' => 'required|exists:products,id',
            'products.*.quantity' => 'required|integer|min:1',
            'products.*.subscription_plan_id' => 'sometimes|required|integer|min:1',
            'subscription_intent_id' => 'sometimes|required|uuid',
            'payment_method' => 'required|exists:payment_gateway_settings,id',
            'billing_address' => 'required|string|max:255',
            'billing_city' => 'required|string|max:255',
            'billing_state' => 'required|string|max:255',
            'billing_zip' => 'nullable|string|max:20',
            'billing_country' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $tierRequested = collect($request->input('products'))->contains(fn ($item) => isset($item['subscription_plan_id']));
        abort_if($request->exists('subscription_intent_id') && (! $tierRequested || ! config('subscription-checkout.signed_in_tiers')), 409);
        if (! $tierRequested || ! config('subscription-checkout.signed_in_tiers')) {
            if ($blocked = \App\Services\Subscriptions\PlanCheckoutGate::previewOnly($request, (int) $environment->id, collect($request->input('products'))->pluck('id')->all())) {
                return $blocked;
            }
        }

        if ($tierRequested) {
            $context = $request->attributes->get(\App\Support\Tenancy\EnvironmentResolver::REQUEST_ATTRIBUTE);
            abort_unless($context?->environment?->isDomainLive() && (int) $context->environment->id === (int) $environment->id, 404);
            abort_unless(count($request->input('products')) === 1 && (int) $request->input('products.0.quantity') === 1, 422, 'Choose one plan per checkout.');
        }

        if (strtolower($request->input('email')) !== strtolower($user->email)) {
            return response()->json([
                'message' => 'Email must match authenticated user',
            ], 403);
        }

        $productsInput = $request->input('products');
        $productIds = collect($productsInput)->pluck('id')->unique()->values();
        $products = Product::whereIn('id', $productIds)->get()->keyBy('id');

        foreach ($productsInput as $item) {
            $product = $products->get($item['id']);

            if (! $product || (string) $product->environment_id !== (string) $environment->id) {
                return response()->json(['message' => 'Product not found in this environment'], 404);
            }

            if (! $product->is_subscription) {
                return response()->json([
                    'message' => 'Subscription-only cart enforced: non-subscription product in cart',
                    'product_id' => $product->id,
                ], 422);
            }
        }

        try {
            DB::beginTransaction();

            $terms = null;
            $intent = null;
            if ($tierRequested) {
                // Serialize first attempts, including classic checkout and independent form intents.
                DB::table('users')->where('id', $user->id)->lockForUpdate()->first(['id']);
                $existing = Order::query()->where('environment_id', $environment->id)
                    ->where('user_id', $user->id)->where('type', Order::TYPE_SUBSCRIPTION_PRODUCT)
                    ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
                    ->whereHas('items', fn ($q) => $q->where('product_id', $productsInput[0]['id'])
                        ->whereNotNull('course_product_plan_id'))->first();
                if ($existing !== null) {
                    DB::rollBack();

                    return response()->json(['success' => false, 'code' => 'payment_status_unverified',
                        'message' => 'Check the existing subscription order before retrying.',
                        'data' => ['order_id' => $existing->id]], 409);
                }
                abort_unless(app(\App\Services\Learner\SubscriptionContentEligibility::class)
                    ->supportsPlainTextCourseProduct((int) $environment->id, (int) $productsInput[0]['id']),
                    409, 'This course cannot yet be protected by a subscription.');
                if ($request->filled('subscription_intent_id')) {
                    $intent = app(\App\Services\Subscriptions\SalesFormTierIntent::class)
                        ->lockForCheckout($request->input('subscription_intent_id'), (int) $environment->id, (int) $user->id);
                    abort_unless((int) $intent->product_id === (int) $productsInput[0]['id']
                        && (int) $intent->course_product_plan_id === (int) $productsInput[0]['subscription_plan_id'], 404);
                    $terms = json_decode($intent->terms, true, flags: JSON_THROW_ON_ERROR);
                } else {
                    $terms = app(\App\Services\Subscriptions\SubscriptionTierQuote::class)
                        ->forPurchase((int) $environment->id, (int) $productsInput[0]['id'], (int) $productsInput[0]['subscription_plan_id'], (int) $user->id);
                }
            }

            event(new UserCreatedDuringCheckout($user, $environment, false));

            $totalAmount = 0;
            $orderItems = [];
            foreach ($productsInput as $item) {
                $product = $products->get($item['id']);
                $price = $terms['price'] ?? $product->discount_price ?? $product->price;
                $quantity = $item['quantity'];
                $total = $terms['price'] ?? $price * $quantity;
                $orderItems[] = ['product' => $product, 'quantity' => $quantity, 'price' => $price, 'total' => $total];
                $totalAmount += $total;
            }

            $firstProductInput = $productsInput[0];
            $firstProduct = $products->get($firstProductInput['id']);

            $order = new Order;
            $order->user_id = $user->id;
            $order->environment_id = $environment->id;
            $order->order_number = 'ORD-'.strtoupper(Str::random(8));
            $order->status = Order::STATUS_PENDING;
            $order->type = Order::TYPE_SUBSCRIPTION_PRODUCT;
            $order->payment_method = $request->input('payment_method');
            $order->billing_name = $request->input('name');
            $order->billing_email = $request->input('email');
            $order->phone_number = $request->input('phone_number');
            $order->billing_address = $request->input('billing_address');
            $order->billing_city = $request->input('billing_city');
            $order->billing_state = $request->input('billing_state');
            $order->billing_zip = $request->input('billing_zip') ?? '00000';
            $order->billing_country = $request->input('billing_country');
            $order->notes = $request->input('notes');
            $order->referral_id = $request->input('referral_id');
            $order->total_amount = $terms['price'] ?? $totalAmount;
            $order->currency = $terms['currency'] ?? $firstProduct->currency;
            $order->save();
            if ($intent !== null) {
                app(\App\Services\Subscriptions\SalesFormTierIntent::class)->consumeForOrder($intent, $order);
            }

            foreach ($orderItems as $item) {
                $orderItem = new OrderItem;
                $orderItem->order_id = $order->id;
                $orderItem->product_id = $item['product']->id;
                $orderItem->quantity = $item['quantity'];
                $orderItem->price = $item['price'];
                $orderItem->total = $item['total'];
                $orderItem->is_subscription = true;
                if ($terms !== null) {
                    $orderItem->course_product_plan_id = $terms['plan_id'];
                    $orderItem->course_product_plan_terms = json_encode($terms, JSON_THROW_ON_ERROR);
                }
                $orderItem->save();
            }

            // Resolved against the effective environment: a centralized tenant's
            // gateway belongs to the provider, and a scoped find() cannot see it.
            $gatewaySettings = app(PaymentGatewayResolver::class)
                ->forId($request->input('payment_method'), (int) $environmentId);
            if (! $gatewaySettings) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Payment method not available',
                ], 400);
            }

            if ($terms !== null) {
                abort_unless(\App\Services\Subscriptions\ManualPlanGateway::accepts($gatewaySettings, (int) $environmentId), 422,
                    'Choose a live Stripe account owned by this training space.');
                // The provider can accept a payment even if its response is lost.
                // Keep the order and form intent committed before contacting it.
                DB::commit();
            }

            $paymentService = $this->makePaymentService();
            $paymentResult = $paymentService->createPayment(
                $order->id,
                $gatewaySettings->code,
                [],
                $environment->name,
                $terms === null ? null : (int) $gatewaySettings->id
            );

            if ($terms !== null && ! ($paymentResult['success'] ?? false)) {
                if (($paymentResult['code'] ?? null) === 'tier_quote_mismatch') {
                    return response()->json(['success' => false, 'code' => 'tier_quote_mismatch',
                        'message' => 'The charge does not match the selected subscription plan.'], 409);
                }

                // The provider may have accepted an attempt before a failure or
                // timeout. Keep the existing order for reconciliation, do not
                // claim success, notify, or invite an automatic new attempt.
                return response()->json(['success' => false, 'code' => 'payment_status_unverified',
                    'message' => 'We could not verify whether payment started. Check the existing order before retrying.',
                    'data' => ['order_id' => $order->id]], 409);
            }

            $responseData = [
                'user' => $user,
                'transaction' => $paymentResult['transaction'] ?? null,
                'order' => $order,
            ];
            $responseData = array_merge($responseData, $this->buildPaymentResponseData($paymentResult));

            if ($terms === null) {
                DB::commit();
            }

            // Dispatch OrderCreated notification
            try {
                $order->load(['user']);
                if ($order->user) {
                    $order->user->notify(new OrderCreated($order, app(TelegramService::class)));
                }
            } catch (\Exception $e) {
                Log::error('Failed to send OrderCreated notification: '.$e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Payment processing initiated',
                'data' => $responseData,
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Subscription product subscribe error: '.$e->getMessage(), [
                'environment_id' => $environmentId,
                'user_id' => $user->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Checkout failed: '.$e->getMessage(),
            ], 500);
        }
    }

    public function renew(Request $request, int $subscriptionId): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $subscription = ProductSubscription::with(['product', 'environment'])->find($subscriptionId);

        if (! $subscription) {
            return response()->json(['message' => 'Subscription not found'], 404);
        }

        if ((int) $subscription->user_id !== (int) $user->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validator = Validator::make($request->all(), [
            'payment_method' => 'required|exists:payment_gateway_settings,id',
            'payment_data' => 'sometimes|array',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $product = $subscription->product;
        $environment = $subscription->environment;

        if (! $product || ! $environment) {
            return response()->json(['message' => 'Invalid subscription record'], 400);
        }

        if (! $product->is_subscription) {
            return response()->json(['message' => 'Product is not a subscription product'], 400);
        }

        if (OrderItem::query()->where('subscription_id', $subscription->id)->whereNotNull('course_product_plan_id')->exists()) {
            if (! config('subscription-checkout.signed_in_tiers') || ! config('subscription-checkout.stripe_tier_renewals')) {
                return response()->json(['code' => 'subscription_plan_renewal_unavailable'], 409);
            }

            $context = $request->attributes->get(\App\Support\Tenancy\EnvironmentResolver::REQUEST_ATTRIBUTE);
            abort_unless($context?->environment?->isDomainLive() && (int) $context->environment->id === (int) $environment->id, 404);
            $input = $request->validate(['previous_order_item_id' => 'required|integer|min:1']);
            abort_unless(app(\App\Services\Learner\SubscriptionContentEligibility::class)
                ->supportsPlainTextCourseProduct((int) $environment->id, (int) $product->id), 409);

            $gatewayId = (int) $request->input('payment_method');
            $gateway = app(PaymentGatewayResolver::class)->forId($gatewayId, (int) $environment->id);
            abort_unless(\App\Services\Subscriptions\ManualPlanGateway::accepts($gateway, (int) $environment->id), 422, 'Choose a Stripe account owned by this training space.');
            $order = app(\App\Services\Subscriptions\ReserveTierRenewal::class)->reserve(
                (int) $environment->id, (int) $user->id, $subscriptionId, (int) $input['previous_order_item_id'], $gatewayId,
            );

            // A crashed or timed-out sender cannot cause a second dispatch. A signed
            // receipt can recover the attempt after the reply from Stripe was lost.
            if ($order->status !== Order::STATUS_PENDING || DB::transactionLevel() !== 0
                || DB::table('tier_renewal_reservations')->where('order_id', $order->id)
                    ->whereNull('dispatch_claimed_at')->update(['dispatch_claimed_at' => now()]) !== 1) {
                return response()->json(['success' => false, 'code' => 'payment_status_unverified',
                    'data' => ['order_id' => $order->id]], 409);
            }

            $result = $this->makePaymentService()->createPayment($order->id, 'stripe', [], $environment->name, $gatewayId);
            if (! ($result['success'] ?? false)) {
                return response()->json(['success' => false, 'code' => ($result['code'] ?? null) === 'tier_quote_mismatch'
                    ? 'tier_quote_mismatch' : 'payment_status_unverified', 'data' => ['order_id' => $order->id]], 409);
            }

            return response()->json(['success' => true, 'data' => array_merge([
                'order' => $order, 'transaction' => $result['transaction'] ?? null,
            ], $this->buildPaymentResponseData($result))]);
        }

        try {
            DB::beginTransaction();

            event(new UserCreatedDuringCheckout($user, $environment, false));

            $price = $product->discount_price ?? $product->price;
            $totalAmount = $price;

            $order = new Order;
            $order->user_id = $user->id;
            $order->environment_id = $environment->id;
            $order->order_number = 'ORD-'.strtoupper(Str::random(8));
            $order->status = Order::STATUS_PENDING;
            $order->type = Order::TYPE_SUBSCRIPTION_PRODUCT;
            $order->payment_method = $request->input('payment_method');
            $order->billing_name = $user->name;
            $order->billing_email = $user->email;
            $order->total_amount = $totalAmount;
            $order->currency = $product->currency;
            $order->save();

            $orderItem = new OrderItem;
            $orderItem->order_id = $order->id;
            $orderItem->product_id = $product->id;
            $orderItem->quantity = 1;
            $orderItem->price = $price;
            $orderItem->total = $totalAmount;
            $orderItem->is_subscription = true;
            $orderItem->subscription_id = $subscription->id;
            $orderItem->subscription_status = $subscription->status;
            $orderItem->save();

            // The subscription's environment is the tenant; the resolver converts
            // it to whichever environment actually owns the gateway.
            $gatewaySettings = app(PaymentGatewayResolver::class)
                ->forId($request->input('payment_method'), (int) $subscription->environment_id);
            if (! $gatewaySettings) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Payment method not available',
                ], 400);
            }

            $paymentService = $this->makePaymentService();
            $paymentResult = $paymentService->createPayment(
                $order->id,
                $gatewaySettings->code,
                $request->input('payment_data', []),
                $environment->name
            );

            $responseData = [
                'user' => $user,
                'transaction' => $paymentResult['transaction'] ?? null,
                'order' => $order,
                'subscription' => $subscription,
            ];
            $responseData = array_merge($responseData, $this->buildPaymentResponseData($paymentResult));

            DB::commit();

            // Dispatch OrderCreated notification
            try {
                $order->load(['user']);
                if ($order->user) {
                    $order->user->notify(new OrderCreated($order, app(TelegramService::class)));
                }
            } catch (\Exception $e) {
                Log::error('Failed to send OrderCreated notification: '.$e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Payment processing initiated',
                'data' => $responseData,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Subscription product renewal error: '.$e->getMessage(), [
                'subscription_id' => $subscriptionId,
                'user_id' => $user->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Renewal failed: '.$e->getMessage(),
            ], 500);
        }
    }

    public function cancel(Request $request, int $subscriptionId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $subscription = ProductSubscription::find($subscriptionId);
        if (! $subscription) {
            return response()->json(['message' => 'Subscription not found'], 404);
        }
        if ((int) $subscription->user_id !== (int) $user->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validator = Validator::make($request->all(), ['cancel_at_period_end' => 'sometimes|boolean']);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $cancelAtPeriodEnd = (bool) $request->input('cancel_at_period_end', true);
        if ($subscription->status === 'canceled') {
            return response()->json(['success' => false, 'message' => 'Subscription already canceled'], 400);
        }

        DB::transaction(function () use ($subscription, $cancelAtPeriodEnd) {
            if ($cancelAtPeriodEnd) {
                $subscription->status = 'cancel_pending';
                $subscription->canceled_at = $subscription->canceled_at ?? now();
            } else {
                $subscription->status = 'canceled';
                $subscription->canceled_at = now();
                $subscription->ends_at = now();
            }
            $subscription->save();
        });

        return response()->json([
            'success' => true,
            'message' => $cancelAtPeriodEnd ? 'Subscription will cancel at period end' : 'Subscription canceled',
            'data' => ['subscription' => $subscription->fresh()],
        ]);
    }

    public function pause(Request $request, int $subscriptionId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $subscription = ProductSubscription::find($subscriptionId);
        if (! $subscription) {
            return response()->json(['message' => 'Subscription not found'], 404);
        }
        if ((int) $subscription->user_id !== (int) $user->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        if ($subscription->status === 'canceled') {
            return response()->json(['success' => false, 'message' => 'Cannot pause a canceled subscription'], 400);
        }
        if ($subscription->paused_at) {
            return response()->json(['success' => false, 'message' => 'Subscription already paused'], 400);
        }

        DB::transaction(function () use ($subscription) {
            $subscription->status = 'paused';
            $subscription->paused_at = now();
            $subscription->save();
        });

        return response()->json(['success' => true, 'message' => 'Subscription paused', 'data' => ['subscription' => $subscription->fresh()]]);
    }

    public function resume(Request $request, int $subscriptionId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $subscription = ProductSubscription::find($subscriptionId);
        if (! $subscription) {
            return response()->json(['message' => 'Subscription not found'], 404);
        }
        if ((int) $subscription->user_id !== (int) $user->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        if ($subscription->status === 'canceled') {
            return response()->json(['success' => false, 'message' => 'Cannot resume a canceled subscription'], 400);
        }
        if (! $subscription->paused_at) {
            return response()->json(['success' => false, 'message' => 'Subscription is not paused'], 400);
        }

        $pausedAt = $subscription->paused_at;

        DB::transaction(function () use ($subscription, $pausedAt) {
            $pausedSeconds = now()->diffInSeconds($pausedAt);

            if ($subscription->ends_at) {
                $subscription->ends_at = $subscription->ends_at->copy()->addSeconds($pausedSeconds);
            }

            $subscription->paused_at = null;
            $subscription->status = $subscription->canceled_at ? 'cancel_pending' : 'active';
            $subscription->save();
        });

        return response()->json(['success' => true, 'message' => 'Subscription resumed', 'data' => ['subscription' => $subscription->fresh()]]);
    }

    public function continuePayment(Request $request, int $orderId): JsonResponse
    {
        $user = $request->user();

        $order = Order::find($orderId);

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        if ($user->id !== $order->user_id) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access to this order',
            ], 403);
        }

        if ($order->type !== Order::TYPE_SUBSCRIPTION_PRODUCT) {
            return response()->json([
                'success' => false,
                'message' => 'This order is not a subscription product order',
            ], 400);
        }

        if ($order->hasSubscriptionTier()) {
            return response()->json(['success' => false, 'code' => 'payment_status_unverified',
                'message' => 'Reconcile the existing subscription payment before retrying.'], 409);
        }

        if ($order->status !== Order::STATUS_PENDING) {
            return response()->json([
                'success' => false,
                'message' => 'Only pending orders can continue payment',
                'order_status' => $order->status,
            ], 400);
        }

        $validator = Validator::make($request->all(), [
            'payment_method' => 'required|string',
            'payment_data' => 'sometimes|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $order->load(['items.product', 'user']);

        $paymentMethod = $request->input('payment_method');
        $paymentData = $request->input('payment_data', []);

        try {
            // order->environment_id stays the tenant, which owns no gateway when
            // payments are centralized; the resolver converts it before lookup.
            $resolver = app(PaymentGatewayResolver::class);
            $paymentGatewaySetting = is_numeric($paymentMethod)
                ? $resolver->forId($paymentMethod, (int) $order->environment_id)
                : $resolver->forCode((string) $paymentMethod, (int) $order->environment_id);

            if (! $paymentGatewaySetting) {
                return response()->json([
                    'success' => false,
                    'message' => 'Payment method not available',
                ], 400);
            }

            $paymentService = $this->makePaymentService();

            $result = $paymentService->processPayment($order->id, [
                'payment_method' => $paymentGatewaySetting->code,
                'environment_id' => $order->environment_id,
                ...$paymentData,
            ]);

            $order->payment_method = $paymentGatewaySetting->id;
            $order->save();

            $responseData = [];
            $responseData['user'] = $user;
            $responseData['transaction'] = $result['transaction'] ?? null;
            $responseData['order'] = $order;
            $responseData = array_merge($responseData, $this->buildPaymentResponseData($result));

            return response()->json([
                'success' => true,
                'message' => 'Payment processing initiated',
                'data' => $responseData,
            ]);
        } catch (\Exception $e) {
            Log::error('Subscription product payment continuation error: '.$e->getMessage(), [
                'order_id' => $order->id,
                'payment_method' => $paymentMethod,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Payment processing failed: '.$e->getMessage(),
            ], 500);
        }
    }
}
