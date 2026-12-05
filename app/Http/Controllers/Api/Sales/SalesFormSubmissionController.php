<?php

namespace App\Http\Controllers\Api\Sales;

use App\Events\MetaSalesFormCompleted;
use App\Events\OrderCompleted;
use App\Events\OrderPlaced;
use App\Events\SalesFormSubmitted;
use App\Events\UserCreatedDuringCheckout;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAcademyStaff;
use App\Models\Enrollment;
use App\Models\Environment;
use App\Models\EnvironmentUser;
use App\Models\MarketingConsent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SalesForm;
use App\Services\PaymentGateways\FlutterwaveSpaceCheckout;
use App\Models\SalesFormSubmission;
use App\Models\Transaction;
use App\Models\User;
use App\Services\MetaConversionsService;
use App\Support\Sales\SalesFormCheckoutToken;
use App\Support\Sales\SalesFormPhone;
use App\Support\Tenancy\TenantUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SalesFormSubmissionController extends Controller
{
    /**
     * Public: render a published sales form by slug.
     *
     * GET /api/sales-forms/public/{slug}
     */
    public function publicShow($slug)
    {
        $form = SalesForm::withoutGlobalScopes()
            ->with([
                'fields',
                'products:id,name,slug,price,discount_price,currency,thumbnail_path,is_subscription',
                'products.courses:id,title,template_id',
                'products.courses.template:id',
                'products.courses.template.blocks:id,template_id,title,order',
            ])
            ->where('slug', $slug)
            ->where('status', SalesForm::STATUS_PUBLISHED)
            ->first();

        if (! $form) {
            return response()->json([
                'success' => false,
                'message' => 'Form not found or not published.',
            ], 404);
        }

        // Track a view (non-blocking)
        $form->increment('views_count');

        return response()->json([
            'success' => true,
            'data' => $form,
        ]);
    }

    /**
     * Public: submit a sales form. Runs the pre-enrollment workflow.
     *
     * POST /api/sales-forms/public/{slug}/submit
     */
    public function submit(Request $request, $slug)
    {
        $form = SalesForm::withoutGlobalScopes()
            ->with(['fields', 'products', 'accessBlocks'])
            ->where('slug', $slug)
            ->where('status', SalesForm::STATUS_PUBLISHED)
            ->first();

        if (! $form) {
            return response()->json([
                'success' => false,
                'message' => 'Form not found or not published.',
            ], 404);
        }

        // Build dynamic validation rules from the form fields.
        $rules = ['answers' => 'required|array'];
        $answers = $request->input('answers');
        foreach ($form->fields as $field) {
            $key = 'answers.'.$field->field_key;
            $fieldRules = $field->is_required ? ['required'] : ['nullable'];
            if ($field->type === 'email') {
                $fieldRules[] = 'email';
            }
            if ($field->type === 'phone') {
                $fieldRules[] = static function ($attribute, $value, $fail): void {
                    if (SalesFormPhone::normalize($value) === null) {
                        $fail(__('Enter a valid phone number with its country code.'));
                    }
                };
                if (is_array($answers) && array_key_exists($field->field_key, $answers)) {
                    $answers[$field->field_key] = SalesFormPhone::normalize($answers[$field->field_key])
                        ?? $answers[$field->field_key];
                }
            }
            $rules[$key] = $fieldRules;
        }
        // Email + name identify the learner. Password is optional: public forms
        // use guest checkout, and the account gets a set-password link instead.
        $rules['email'] = 'required|email|max:255';
        $rules['name'] = 'required|string|max:255';
        $rules['password'] = 'nullable|string|min:8';
        $rules['marketing_consent'] = 'nullable|array:email,whatsapp';
        $rules['marketing_consent.email'] = 'nullable|boolean';
        $rules['marketing_consent.whatsapp'] = 'nullable|boolean';
        $rules['marketing_terms_version'] = [
            'nullable',
            'string',
            Rule::in([SalesFormSubmission::MARKETING_TERMS_VERSION]),
        ];
        // Malformed optional measurement data must never block a registration.
        // It is sanitized independently below, and saved only under explicit consent.

        $validator = Validator::make($request->all(), $rules);
        $validator->after(function ($validator) use ($request): void {
            $consent = $request->input('marketing_consent', []);
            $hasGrantedChannel = (bool) ($consent['email'] ?? false)
                || (bool) ($consent['whatsapp'] ?? false);

            if ($hasGrantedChannel && ! $request->filled('marketing_terms_version')) {
                $validator->errors()->add(
                    'marketing_terms_version',
                    'A server-approved marketing terms version is required when granting marketing consent.'
                );
            }
        });
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $request->merge(['answers' => $answers]);

        // Resolve which products to enroll into. A product_select field may carry
        // selected ids; otherwise default to all products attached to the form.
        $selectedProductIds = $this->resolveSelectedProductIds($form, $request->input('answers', []));
        $products = $form->products->whereIn('id', $selectedProductIds)->values();
        if ($products->isEmpty()) {
            $products = $form->products;
        }

        if ($products->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'This form has no products attached.',
            ], 400);
        }

        if (in_array(($form->settings['payment_gateway_code'] ?? null),[FlutterwaveSpaceCheckout::CODE,'campay'],true)
            && ! $products->every(fn ($product) => $product->currency === 'XAF')) {
            return FlutterwaveSpaceCheckout::unsupportedCurrency();
        }

        $environmentId = $form->environment_id;
        $environment = Environment::find($environmentId);
        if (! $environment) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid environment.',
            ], 400);
        }

        if ($request->exists('subscription_plan_id') && config('subscription-checkout.signed_in_tiers')) {
            $learner = $request->user('sanctum');
            abort_unless($learner, 401);
            $context = $request->attributes->get(\App\Support\Tenancy\EnvironmentResolver::REQUEST_ATTRIBUTE);
            abort_unless($context?->environment?->isDomainLive() && (int) $context->environment->id === (int) $environment->id, 404);
            abort_unless(strcasecmp($learner->email, $request->email) === 0, 403);
            $selected = $request->validate(['subscription_plan_id' => 'required|integer|min:1']);
            abort_unless($products->count() === 1, 422, 'Choose one subscription product.');
            abort_unless(app(\App\Services\Learner\SubscriptionContentEligibility::class)
                ->supportsPlainTextCourseProduct((int) $environment->id, (int) $products->first()->id),
                409, 'This course cannot yet be protected by a subscription.');

            $answers = $validator->validated()['answers'];
            abort_if(strlen(json_encode($answers, JSON_THROW_ON_ERROR)) > 16384, 422, 'Form answers are too large.');
            $intent = app(\App\Services\Subscriptions\SalesFormTierIntent::class)->issue(
                (int) $environment->id, (int) $learner->id, $slug, (int) $products->first()->id,
                (int) $selected['subscription_plan_id'], $answers,
            );

            return response()->json(['data' => ['subscription_intent_id' => $intent]], 201)->header('Cache-Control', 'private, no-store');
        }

        if ($blocked = \App\Services\Subscriptions\PlanCheckoutGate::previewOnly($request, (int) $environment->id, $products->pluck('id')->all())) {
            return $blocked;
        }

        $meta = app(MetaConversionsService::class);
        // Measurement is enabled for every valid form submission. The client
        // no longer has to opt in; identifiers are still only accepted from the
        // verified BootCamps origin.
        $measurementConsent = $meta->permitsFormOrigin($environment, $request->header('Origin'));

        try {
            DB::beginTransaction();

            // 1. Find-or-create the learner by email. Guest checkout omits the
            // password; the account is created with a random one and the
            // UserCreatedDuringCheckout listener sends a set-password link.
            $userExisted = false;
            $passwordSetupRequired = false;
            $phone = $this->extractFieldValue($form, $request->input('answers', []), 'phone');
            $user = User::where('email', $request->email)->first();
            if (! $user) {
                $plainPassword = $request->input('password');
                $passwordSetupRequired = blank($plainPassword);
                $plainPassword = $plainPassword ?: Str::password(32);

                $user = User::create([
                    'name' => $request->name,
                    'email' => $request->email,
                    'password' => Hash::make($plainPassword),
                    'role' => 'learner',
                    'whatsapp_number' => $phone ?: null,
                ]);
            } else {
                $userExisted = true;
                $this->ensureEnvironmentMembership($user, $environment);

                if (blank($user->whatsapp_number) && filled($phone)) {
                    $user->whatsapp_number = $phone;
                    $user->save();
                }
            }

            // 2. Generate access code + persist submission.
            $marketingConsent = $request->input('marketing_consent', []);
            $termsVersion = $request->input('marketing_terms_version');
            $submissionTermsVersion = $termsVersion ?? SalesFormSubmission::MARKETING_TERMS_VERSION;
            $submission = SalesFormSubmission::create([
                'sales_form_id' => $form->id,
                'environment_id' => $environmentId,
                'user_id' => $user->id,
                'access_code' => SalesFormSubmission::generateUniqueAccessCode(),
                'answers' => $request->input('answers', []),
                'name' => $request->name,
                'email' => $request->email,
                'phone' => $phone,
                'marketing_terms_version' => $submissionTermsVersion,
                'status' => SalesFormSubmission::STATUS_PENDING,
                'meta_fbp' => $measurementConsent ? $meta->browserIdentifier($request->input('meta.fbp'), 'fbp') : null,
                'meta_fbc' => $measurementConsent ? $meta->browserIdentifier($request->input('meta.fbc'), 'fbc') : null,
                'client_ip' => $measurementConsent ? $request->ip() : null,
                'client_user_agent' => $measurementConsent ? substr((string) $request->userAgent(), 0, 1024) : null,
            ]);

            if ($measurementConsent) {
                MarketingConsent::grant($submission, MetaConversionsService::ADS_CONSENT_CHANNEL, 'sales_form',
                    MetaConversionsService::ADS_CONSENT_VERSION, now());
            }

            foreach (['email', 'whatsapp'] as $channel) {
                if ((bool) ($marketingConsent[$channel] ?? false)) {
                    MarketingConsent::grant(
                        $submission,
                        $channel,
                        'sales_form',
                        $termsVersion,
                        now()
                    );
                }
            }

            $form->increment('submissions_count');

            // 3. Provisional enrollments for each course in each PAID product.
            // Free products grant full access immediately (below), so their
            // courses must NOT be marked provisional — the OrderCompleted
            // listener that fires for them creates the real (non-provisional)
            // enrollments, exactly like the storefront free-checkout path.
            $enrolledCourseIds = [];
            foreach ($products as $product) {
                if ($this->isFreeProduct($product)) {
                    continue;
                }

                foreach ($product->courses as $course) {
                    if (in_array($course->id, $enrolledCourseIds)) {
                        continue;
                    }
                    $existing = Enrollment::withoutGlobalScopes()
                        ->where('user_id', $user->id)
                        ->where('course_id', $course->id)
                        ->where('environment_id', $environmentId)
                        ->whereNull('deleted_at')
                        ->first();

                    if (! $existing) {
                        Enrollment::create([
                            'user_id' => $user->id,
                            'course_id' => $course->id,
                            'environment_id' => $environmentId,
                            'status' => Enrollment::STATUS_ENROLLED,
                            'progress_percentage' => 0,
                            'last_activity_at' => now(),
                            'is_provisional' => true,
                            'sales_form_id' => $form->id,
                        ]);
                    }
                    $enrolledCourseIds[] = $course->id;
                }
            }

            // 4. One order per product. Paid products get a PENDING order with a
            // payment link; free products are completed immediately (with no
            // payment link) and get OrderCompleted fired below so the learner is
            // granted the included course(s) and any digital assets right away.
            $orders = [];
            $freeOrders = [];
            $pendingPaidOrders = [];
            foreach ($products as $product) {
                $price = (float) ($product->discount_price ?? $product->price ?? 0);
                $isFree = $this->isFreeProduct($product);
                $order = Order::create([
                    'user_id' => $user->id,
                    'environment_id' => $environmentId,
                    'order_number' => 'ORD-'.strtoupper(Str::random(8)),
                    'status' => $isFree ? Order::STATUS_COMPLETED : Order::STATUS_PENDING,
                    'type' => Order::TYPE_SALES_FORM,
                    'total_amount' => $price,
                    'currency' => $product->currency ?? 'USD',
                    'payment_method' => $isFree ? 'free' : 'sales_form',
                    'billing_name' => $user->name,
                    'billing_email' => $user->email,
                    'sales_form_submission_id' => $submission->id,
                ]);

                if (filled($phone)) {
                    $order->phone_number = $phone;
                    $order->save();
                }

                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'price' => $price,
                    'discount' => 0,
                    'total' => $price,
                    'is_subscription' => false,
                ]);

                $order->setRelation('environment', $environment);
                if ($isFree) {
                    $freeOrders[] = $order;
                } else {
                    $pendingPaidOrders[] = $order;
                }

                $orders[] = [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'product' => ['id' => $product->id, 'name' => $product->name],
                    'amount' => $price,
                    'currency' => $order->currency,
                    'status' => $order->status,
                    // A completed (free) order must never surface a payment link.
                    'payment_url' => $isFree ? null : $order->continue_payment_url,
                    'checkout_token' => $isFree ? null : SalesFormCheckoutToken::issue($order),
                    'payment_type' => $isFree ? 'free' : 'payment',
                ];
            }

            DB::commit();

            // Grant free products immediately: completing the order runs the
            // OrderCompleted listener, which creates the real enrollments for the
            // included courses and delivers any digital product assets.
            foreach ($freeOrders as $order) {
                event(new OrderCompleted($order));
            }

            // If every order on this submission is already completed (i.e. all of
            // the attached products were free), complete the submission too.
            $pendingOrderCount = Order::withoutGlobalScopes()
                ->where('sales_form_submission_id', $submission->id)
                ->where('status', '!=', Order::STATUS_COMPLETED)
                ->count();
            if ($pendingOrderCount === 0) {
                $submission->update(['status' => SalesFormSubmission::STATUS_COMPLETED]);
            }

            if (! $userExisted) {
                event(new UserCreatedDuringCheckout($user, $environment, true, $passwordSetupRequired));
            }

            // Marketing automation: notify the instructor of the new lead
            event(new SalesFormSubmitted($submission));

            // Marketing automation: give the buyer the continue-payment link for
            // every pending order. Sales-form orders now follow the same
            // order_placed trigger as storefront orders; the listener is queued
            // after commit.
            foreach ($pendingPaidOrders as $order) {
                event(new OrderPlaced($order));
            }

            if ($measurementConsent) {
                try {
                    event(new MetaSalesFormCompleted($submission, ! $userExisted));
                } catch (\Throwable $exception) {
                    // A synchronous queue/transport problem cannot reverse a
                    // registration that is already committed.
                    Log::warning('Meta form event dispatch failed', ['exception' => $exception::class]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => $userExisted
                    ? 'An account with this email already exists. We have added this space to your account. Log in with your existing KURSA password to continue.'
                    : 'Your account has been created. Check your email and WhatsApp for a link to set your password.',
                'user_existed' => $userExisted,
                'email' => $user->email,
                'login_url' => TenantUrl::to($environment, '/auth/login'),
                'access_code' => $submission->access_code,
                'submission_id' => $submission->id,
                'meta_registration_event_id' => $measurementConsent && ! $userExisted
                    ? MetaConversionsService::registrationEventId($submission)
                    : null,
                'orders' => $orders,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Sales form submission failed', [
                'slug' => $slug,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to submit form: '.$e->getMessage(),
            ], 500);
        }
    }

    /** Public checkout details for the paid order created by a sales form. */
    public function checkoutOrder(Request $request, $orderId)
    {
        $order = Order::withoutGlobalScopes()->with('items.product:id,name')->find($orderId);
        if (! $order || ! SalesFormCheckoutToken::valid($request->query('checkout_token'), $order)) {
            return response()->json(['message' => 'Invalid checkout link'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'total_amount' => $order->total_amount,
                'total' => $order->total_amount,
                'currency' => $order->currency,
                'currency_code' => $order->currency,
                'items' => $order->items->map(fn ($item) => [
                    'product_id' => $item->product_id,
                    'name' => $item->product?->name,
                    'quantity' => $item->quantity,
                    'price' => (float) $item->price,
                    'is_subscription' => false,
                ]),
            ],
        ]);
    }

    private function ensureEnvironmentMembership(User $user, Environment $environment): void
    {
        EnvironmentUser::firstOrCreate(
            [
                'environment_id' => $environment->id,
                'user_id' => $user->id,
            ],
            [
                'role' => 'learner',
                'permissions' => [],
                'joined_at' => now(),
                'use_environment_credentials' => false,
                'is_account_setup' => false,
            ]
        );
    }

    /**
     * Trainer: manually complete an order (offline payment received).
     * Completes the order, records a transaction + commission, and lifts
     * provisional access on the related enrollments.
     *
     * POST /api/sales-forms/orders/{orderId}/complete
     */
    public function completeOrder(Request $request, $orderId)
    {
        $order = Order::with(['items.product.courses', 'salesFormSubmission'])
            ->where('environment_id', $request->attributes->get(EnsureAcademyStaff::ACADEMY_ID))
            ->where('type', Order::TYPE_SALES_FORM)
            ->findOrFail($orderId);

        if ($order->status === Order::STATUS_COMPLETED) {
            return response()->json([
                'success' => false,
                'message' => 'Order is already completed.',
            ], 400);
        }

        try {
            DB::beginTransaction();

            $order->update(['status' => Order::STATUS_COMPLETED]);

            // Record a transaction for commission tracking.
            $transaction = Transaction::create([
                'order_id' => $order->id,
                'environment_id' => $order->environment_id,
                'customer_id' => $order->user_id,
                'customer_email' => $order->billing_email,
                'customer_name' => $order->billing_name,
                'amount' => $order->total_amount,
                'fee_amount' => 0,
                'tax_amount' => 0,
                'total_amount' => $order->total_amount,
                'currency' => $order->currency,
                'status' => Transaction::STATUS_COMPLETED,
                'payment_method' => 'sales_form_manual',
                'description' => 'Sales form order manual completion: '.$order->order_number,
                'paid_at' => now(),
                'purpose' => Transaction::PURPOSE_MANUAL_RECEIPT,
                'source_type' => 'order',
                'source_id' => $order->id,
                'expected_amount' => $order->total_amount,
                'expected_currency' => $order->currency ?? 'USD',
                'platform_fee_amount' => 0,
            ]);

            // KURSA licensing transition (Phase 2): sales-form manual completions carry 0%
            // platform commission, so no InstructorCommission (payout liability) record is
            // created for the course sale (doc §9.1).

            // Lift provisional access on enrollments for the courses in this order.
            $courseIds = $order->items
                ->flatMap(fn ($item) => optional($item->product)->courses ?? collect())
                ->pluck('id')
                ->unique()
                ->all();

            if (! empty($courseIds)) {
                Enrollment::withoutGlobalScopes()
                    ->where('user_id', $order->user_id)
                    ->where('environment_id', $order->environment_id)
                    ->whereIn('course_id', $courseIds)
                    ->where('is_provisional', true)
                    ->update(['is_provisional' => false]);
            }

            // If all orders on the submission are completed, mark it completed.
            if ($order->salesFormSubmission) {
                $pendingCount = Order::withoutGlobalScopes()
                    ->where('sales_form_submission_id', $order->sales_form_submission_id)
                    ->where('status', '!=', Order::STATUS_COMPLETED)
                    ->count();
                if ($pendingCount === 0) {
                    $order->salesFormSubmission->update(['status' => SalesFormSubmission::STATUS_COMPLETED]);
                }
            }

            DB::commit();

            event(new OrderCompleted($order));

            return response()->json([
                'success' => true,
                'message' => 'Order completed and access unlocked.',
                'data' => $order->fresh(),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to complete order: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Resolve selected product ids from a product_select field answer.
     */
    private function resolveSelectedProductIds(SalesForm $form, array $answers): array
    {
        foreach ($form->fields as $field) {
            if ($field->type === 'product_select') {
                $value = $answers[$field->field_key] ?? null;
                if (is_array($value)) {
                    return array_map('intval', $value);
                }
                if (! empty($value)) {
                    return [(int) $value];
                }
            }
        }

        return [];
    }

    /**
     * Extract the first value for a given field type from answers.
     */
    private function extractFieldValue(SalesForm $form, array $answers, string $type): ?string
    {
        foreach ($form->fields as $field) {
            if ($field->type === $type) {
                $value = $answers[$field->field_key] ?? null;

                return is_scalar($value) ? (string) $value : null;
            }
        }

        return null;
    }

    /**
     * Whether a product should be granted immediately, with no payment step.
     *
     * Mirrors the storefront free-checkout decision: a product is free when it
     * is flagged free, or when its effective (discounted) price is zero.
     */
    private function isFreeProduct(Product $product): bool
    {
        return (bool) $product->is_free
            || ((float) ($product->discount_price ?? $product->price ?? 0)) <= 0;
    }
}
