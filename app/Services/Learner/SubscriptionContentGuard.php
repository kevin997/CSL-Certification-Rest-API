<?php

namespace App\Services\Learner;

use App\Models\Enrollment;
use App\Models\User;
use App\Support\EffectiveAuthContext;
use Illuminate\Support\Facades\DB;

final class SubscriptionContentGuard
{
    public function protected(int $space, int $template, ?int $course = null): bool
    {
        return DB::table('courses as c')->where('c.environment_id', $space)->where('c.template_id', $template)
            ->when($course !== null, fn ($q) => $q->where('c.id', $course))
            ->where(function ($q) use ($space) {
                $q->whereExists(fn ($s) => $s->selectRaw('1')->from('product_courses as pc')
                    ->join('products as p', 'p.id', '=', 'pc.product_id')->join('course_product_plans as cp', 'cp.product_id', '=', 'p.id')
                    ->whereColumn('pc.course_id', 'c.id')->where('p.environment_id', $space)
                    ->where(function ($plans) {
                        $plans->where('cp.active', true)->orWhereExists(fn ($items) => $items
                            ->selectRaw('1')->from('order_items as oi')->whereColumn('oi.course_product_plan_id', 'cp.id'));
                    }))
                    ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('paid_course_periods as pp')->whereColumn('pp.course_id', 'c.id'));
            })->exists();
    }

    public function allows(User $user, int $space, int $template, ?int $course = null): bool
    {
        return $this->accessDeadline($user, $space, $template, $course) > now()->timestamp;
    }

    /** Zero means no grant; an independent grant has no subscription cutoff. */
    public function accessDeadline(User $user, int $space, int $template, ?int $course = null): int
    {
        if (in_array(EffectiveAuthContext::for($user, $space)['role'], [...config('devices.manager_roles', []), 'super_admin', 'admin'], true)) {
            return PHP_INT_MAX;
        }

        return DB::table('enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
            ->where('e.environment_id', $space)->where('c.environment_id', $space)->where('c.template_id', $template)
            ->when($course !== null, fn ($q) => $q->where('c.id', $course))
            ->where('e.user_id', $user->id)->where('e.is_provisional', false)->where('e.subscription_only', false)
            ->whereNull('e.deleted_at')->whereNull('c.deleted_at')
            ->whereIn('e.status', [Enrollment::STATUS_ENROLLED, Enrollment::STATUS_IN_PROGRESS, Enrollment::STATUS_COMPLETED, 'active'])
            ->exists() ? PHP_INT_MAX : (app(PaidCoursePeriods::class)->endsAt($space, $user->id, $template, $course) ?? 0);
    }
}
