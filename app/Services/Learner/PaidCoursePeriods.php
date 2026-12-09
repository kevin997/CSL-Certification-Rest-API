<?php

namespace App\Services\Learner;

use Illuminate\Support\Facades\DB;

/** Read through the backing receipt so a voided order/refund never remains a grant. */
final class PaidCoursePeriods
{
    public function allowsTemplate(int $space, int $user, int $template, ?int $course = null): bool
    {
        return $this->endsAt($space, $user, $template, $course) !== null;
    }

    public function endsAt(int $space, int $user, int $template, ?int $course = null): ?int
    {
        $now = now();
        $end = DB::table('paid_course_periods as pp')
            ->join('product_subscriptions as s', 's.id', '=', 'pp.product_subscription_id')
            ->join('courses as c', 'c.id', '=', 'pp.course_id')
            ->join('order_items as i', 'i.id', '=', 'pp.order_item_id')
            ->join('orders as o', 'o.id', '=', 'i.order_id')
            ->join('transactions as t', 't.id', '=', 'pp.transaction_id')
            ->where('pp.environment_id', $space)->where('pp.user_id', $user)
            ->where('s.environment_id', $space)->where('s.user_id', $user)
            ->when($course !== null, fn ($q) => $q->where('c.id', $course))
            ->where('c.environment_id', $space)->where('c.template_id', $template)
            ->where('o.environment_id', $space)->where('o.user_id', $user)
            ->where('t.environment_id', $space)->whereColumn('t.order_id', 'o.id')
            ->whereColumn('i.subscription_id', 's.id')->whereColumn('i.product_id', 's.product_id')
            ->whereIn('s.status', ['active','cancel_pending'])
            ->where('o.status', 'completed')->where('t.status', 'completed')
            ->whereNotNull('t.verified_at')->whereNotNull('t.paid_at')->whereNull('t.refunded_at')
            ->whereNull('t.deleted_at')->whereNull('i.deleted_at')->whereNull('o.deleted_at')->whereNull('c.deleted_at')
            ->where('pp.starts_at', '<=', $now)->where('pp.ends_at', '>', $now)->max('pp.ends_at');

        return $end === null ? null : \Illuminate\Support\Carbon::parse($end)->getTimestamp();
    }
}
