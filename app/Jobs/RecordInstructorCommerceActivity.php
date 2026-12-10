<?php

namespace App\Jobs;

use App\Events\EnvironmentNotification;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\UserNotification;
use App\Services\PushNotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class RecordInstructorCommerceActivity implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $space, public int $orderId, public ?int $receiptId = null) {}

    public static function enqueue(int $space, int $order, ?int $receipt = null): void
    {
        DB::afterCommit(static function () use ($space, $order, $receipt): void {
            try {
                Bus::dispatch(new self($space, $order, $receipt));
            } catch (\Throwable $e) {
                // An already committed payment must never be reported as failed when the alert queue is down.
                Log::warning('Instructor commerce notification enqueue failed', ['environment_id' => $space, 'order_id' => $order]);
            }
        });
    }

    public function handle(PushNotificationService $push): void
    {
        $order = DB::table('orders as o')->join('environments as e', 'e.id', '=', 'o.environment_id')
            ->where('o.id', $this->orderId)->where('o.environment_id', $this->space)
            ->whereNull('o.deleted_at')->whereNull('e.deleted_at')->where('e.is_active', true)
            ->whereIn('o.type', [Order::TYPE_STOREFRONT, Order::TYPE_SALES_FORM, Order::TYPE_SUBSCRIPTION_PRODUCT])
            ->first(['o.total_amount', 'o.currency', 'e.owner_id']);
        if (! $order || ! $order->owner_id) {
            return;
        }

        $type = 'instructor_order_placed';
        $title = 'New order';
        $message = 'Open your training space to view the order.';
        if ($this->receiptId !== null) {
            // Completion alone is not evidence of payment (free and manually completed orders exist).
            $verified = DB::table('transactions')->where('id', $this->receiptId)->where('order_id', $this->orderId)
                ->where('environment_id', $this->space)->where('status', 'completed')->whereNotNull('verified_at')
                ->where(fn ($q) => $q->whereNull('purpose')->orWhereIn('purpose', [
                    Transaction::PURPOSE_COURSE_SALE, Transaction::PURPOSE_COURSE_SUBSCRIPTION_INITIAL,
                    Transaction::PURPOSE_COURSE_SUBSCRIPTION_RENEWAL,
                ]))
                ->whereNotNull('paid_at')->whereNotNull('gateway_transaction_id')->whereNull('parent_transaction_id')
                ->whereNull('refunded_at')->whereNull('deleted_at')->where('total_amount', '>', 0)
                ->where('currency', $order->currency)->where('total_amount', $order->total_amount)->exists();
            if (! $verified) {
                return;
            }
            $type = 'instructor_payment_confirmed';
            $title = 'Payment confirmed';
            $message = 'Open your training space to view the payment.';
        }

        // A teacher in another space (or an unrelated teacher here) is not a recipient.
        $assigned = DB::table('order_items as i')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->join('environment_user as m', function ($join) {
                $join->on('m.user_id', '=', 'p.created_by')->on('m.environment_id', '=', 'p.environment_id');
            })->where('i.order_id', $this->orderId)->where('p.environment_id', $this->space)
            ->whereNull('i.deleted_at')->whereNull('p.deleted_at')->where('m.is_active', true)
            ->whereIn('m.role', ['teacher', 'instructor', 'individual_teacher', 'company_teacher'])
            ->distinct()->pluck('m.user_id');
        foreach ($assigned->push($order->owner_id)->unique() as $recipient) {
            $this->deliver($push, (int) $recipient, $type, $title, $message);
        }
    }

    private function deliver(PushNotificationService $push, int $recipient, string $type, string $title, string $message): void
    {
        $data = ['order_id' => $this->orderId, 'url' => '/notifications'];
        $notification = UserNotification::firstOrCreate([
            'environment_id' => $this->space, 'user_id' => $recipient,
            'event_key' => $type.':'.$this->orderId,
        ], compact('type', 'title', 'message', 'data'));
        if (! $notification->wasRecentlyCreated) {
            return;
        }
        try {
            event(new EnvironmentNotification($this->space, $type, $title, $message, $data, $recipient));
        } catch (\Throwable $e) {
            Log::warning('Instructor commerce broadcast unavailable', ['notification_id' => $notification->id]);
        }
        // Device subscriptions are opt-in and scoped to the recipient and space.
        $push->sendToUser($this->space, $recipient, [
            'title' => $title, 'body' => $message,
            'data' => ['type' => $type, 'url' => '/notifications', 'environment_id' => $this->space],
        ]);
    }
}
