<?php

namespace App\Services\Learner;

use App\Models\Enrollment;
use App\Models\Order;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read model only. The checkout and study-room endpoints retain their own authorization. */
final class CoursePaymentCards
{
    private function orders(int $userId, int $spaceId): Builder
    {
        $rows = DB::table('orders as o')->join('order_items as i', 'i.order_id', '=', 'o.id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->join('product_courses as pc', 'pc.product_id', '=', 'p.id')
            ->leftJoin('sales_form_submissions as s', 's.id', '=', 'o.sales_form_submission_id')
            ->where('o.user_id', $userId)->where('o.environment_id', $spaceId)->where('p.environment_id', $spaceId)
            ->whereNull('o.deleted_at')->whereNull('i.deleted_at')->whereNull('p.deleted_at')
            ->where(function ($q) use ($userId, $spaceId) {
                $q->where(function ($q) {
                    $q->where('o.type', Order::TYPE_STOREFRONT)->whereNull('o.sales_form_submission_id');
                })->orWhere(function ($q) use ($userId, $spaceId) {
                    $q->where('o.type', Order::TYPE_SALES_FORM)->where('s.user_id', $userId)
                        ->where('s.environment_id', $spaceId)->whereIn('s.status', ['pending', 'completed']);
                });
            })->where(function ($q) {
                $q->whereIn('o.status', [Order::STATUS_COMPLETED, Order::STATUS_PROCESSING])->orWhere(function ($q) {
                    $q->where('o.status', Order::STATUS_PENDING)->where('o.total_amount', '>', 0)
                        ->where('i.total', '>', 0)->where(function ($q) {
                            $q->whereNull('s.id')->orWhere('s.status', 'pending');
                        });
                });
            });
        // Some checkouts create a pending transaction before the learner opens the gateway.
        // That checkout is resumable; a captured or in-flight collection must never be retried.
        $unsafeTransaction = DB::table('transactions as t')->selectRaw('1')->whereColumn('t.order_id', 'o.id')
            ->where(function ($q) {
                $q->whereNotNull('t.paid_at')->orWhereNull('t.status')
                    ->orWhereNotIn('t.status', ['pending', 'failed', 'cancelled'])
                    ->orWhereIn(DB::raw("LOWER(COALESCE(t.gateway_status, ''))"),
                        ['paid', 'success', 'succeeded', 'completed', 'captured', 'processing', 'in_progress', 'accepted']);
            });
        $rows->select('pc.course_id', 's.sales_form_id', 'o.status', 'o.id')
            ->selectRaw('CASE WHEN o.status <> ? OR EXISTS ('.$unsafeTransaction->toSql().') THEN 1 ELSE 0 END as blocked',
                [Order::STATUS_PENDING, ...$unsafeTransaction->getBindings()]);

        return DB::query()->fromSub($rows, 'card_orders');
    }

    public function pendingCourseIds(int $userId, int $spaceId): Builder
    {
        return $this->orders($userId, $spaceId)->select('course_id')->groupBy('course_id')
            ->havingRaw('MAX(blocked) = 0');
    }

    public function records(int $userId, int $spaceId, Collection $courseIds): Collection
    {
        if ($courseIds->isEmpty()) {
            return collect();
        }

        return $this->orders($userId, $spaceId)->whereIn('course_id', $courseIds->unique()->values()->all())
            ->distinct()->get()->groupBy('course_id');
    }

    public function forCourse(Collection $enrollments, Collection $orders): ?array
    {
        $blocked = $orders->contains(fn ($o) => (bool) $o->blocked);

        if ($enrollments->isNotEmpty()) {
            $active = $enrollments->filter(fn ($e) => in_array($e->status, ['active', Enrollment::STATUS_ENROLLED, Enrollment::STATUS_IN_PROGRESS, Enrollment::STATUS_COMPLETED], true));
            if ($active->isEmpty() || $active->contains(fn ($e) => ! $e->is_provisional || ! $e->sales_form_id)) {
                return null;
            }
            $orders = $orders->whereIn('sales_form_id', $active->pluck('sales_form_id')->all());
        } elseif ($orders->isEmpty() || $blocked) {
            return null;
        }

        $ids = $orders->pluck('id')->unique()->values();

        return ['state' => 'payment_required', 'order_id' => ! $blocked && $ids->count() === 1 ? (int) $ids->first() : null];
    }
}
