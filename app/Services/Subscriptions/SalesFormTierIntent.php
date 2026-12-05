<?php

namespace App\Services\Subscriptions;

use App\Models\Order;
use App\Models\SalesForm;
use App\Models\SalesFormSubmission;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Server-side handoff from a published form to signed-in tier checkout; not exposed while billing is gated. */
final class SalesFormTierIntent
{
    public function __construct(private readonly SubscriptionTierQuote $quotes) {}

    public function issue(int $tenantId, int $learnerId, string $slug, int $productId, int $planId, array $answers = []): string
    {
        return DB::transaction(function () use ($tenantId, $learnerId, $slug, $productId, $planId, $answers) {
            $form = SalesForm::query()->where('environment_id', $tenantId)
                ->where('slug', $slug)->where('status', SalesForm::STATUS_PUBLISHED)
                ->lockForUpdate()->first();
            abort_unless($form && $this->includesProduct((int) $form->id, $productId), 404);

            $terms = $this->quotes->forPurchase($tenantId, $productId, $planId, $learnerId);
            $id = (string) Str::uuid();
            DB::table('sales_form_tier_intents')->insert([
                'id' => $id,
                'environment_id' => $tenantId,
                'sales_form_id' => $form->id,
                'user_id' => $learnerId,
                'product_id' => $productId,
                'course_product_plan_id' => $planId,
                'encrypted_answers' => Crypt::encryptString(json_encode($answers, JSON_THROW_ON_ERROR)),
                'terms' => json_encode($terms, JSON_THROW_ON_ERROR),
                'expires_at' => now()->addMinutes(15),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $id;
        });
    }

    /** Run inside order creation transaction; caller MUST link the order before committing. */
    public function lockForCheckout(string $id, int $tenantId, int $learnerId): object
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        $intent = DB::table('sales_form_tier_intents')->where('id', $id)
            ->where('environment_id', $tenantId)->where('user_id', $learnerId)
            ->whereNull('order_id')->where('expires_at', '>', now())->lockForUpdate()->first();
        abort_unless($intent, 404);
        $form = SalesForm::query()->where('environment_id', $tenantId)->where('status', SalesForm::STATUS_PUBLISHED)->find($intent->sales_form_id);
        abort_unless($form && $this->includesProduct((int) $form->id, (int) $intent->product_id), 404);
        $terms = $this->quotes->forPurchase($tenantId, (int) $intent->product_id, (int) $intent->course_product_plan_id, $learnerId);
        $quoted = json_decode($intent->terms, true, flags: JSON_THROW_ON_ERROR);
        ksort($quoted);
        ksort($terms);
        abort_unless($terms === $quoted, 409, 'Plan terms changed; start again from the sales form.');

        return $intent;
    }

    public function consumeForOrder(object $intent, Order $order): void
    {
        abort_unless(DB::transactionLevel() > 0 && (int) $order->environment_id === (int) $intent->environment_id
            && (int) $order->user_id === (int) $intent->user_id && $order->type === Order::TYPE_SUBSCRIPTION_PRODUCT, 404);
        $claimed = DB::table('sales_form_tier_intents')->where('id', $intent->id)->whereNull('order_id')
            ->update(['order_id' => $order->id, 'encrypted_answers' => null, 'updated_at' => now()]);
        abort_unless($claimed === 1, 409, 'This form checkout was already used.');

        $submission = SalesFormSubmission::create([
            'sales_form_id' => $intent->sales_form_id,
            'environment_id' => $intent->environment_id,
            'user_id' => $intent->user_id,
            'access_code' => SalesFormSubmission::generateUniqueAccessCode(),
            'answers' => $intent->encrypted_answers ? json_decode(Crypt::decryptString($intent->encrypted_answers), true, flags: JSON_THROW_ON_ERROR) : [],
            'name' => $order->billing_name,
            'email' => $order->billing_email,
            'phone' => $order->phone_number,
            'status' => SalesFormSubmission::STATUS_PENDING,
        ]);
        $order->sales_form_submission_id = $submission->id;
        $order->save();
        SalesForm::where('environment_id', $intent->environment_id)->whereKey($intent->sales_form_id)->increment('submissions_count');
    }

    /** Remove only unclaimed expired intents, including their encrypted temporary answers. */
    public function pruneExpired(int $limit = 1000): int
    {
        $cutoff = now();
        $eligible = DB::table('sales_form_tier_intents')->whereNull('order_id')->where('expires_at', '<=', $cutoff);
        $ids = (clone $eligible)->orderBy('expires_at')->orderBy('id')->limit(min(1000, max(1, $limit)))->pluck('id');
        return $ids->isEmpty() ? 0 : $eligible->whereIn('id', $ids)->delete();
    }

    private function includesProduct(int $formId, int $productId): bool
    {
        return DB::table('sales_form_products')->where('sales_form_id', $formId)->where('product_id', $productId)->exists();
    }
}
