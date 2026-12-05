<?php

namespace App\Services\Learner;

use Illuminate\Support\Facades\DB;

/**
 * Conservative eligibility for an initial supported content profile. Not a
 * substitute for testing every read path; call before creating pre-charge orders.
 */
final class SubscriptionContentEligibility
{
    public function supportsPlainTextCourseProduct(int $space, int $product): bool
    {
        $courses = DB::table('product_courses as pc')->join('courses as c', 'c.id', '=', 'pc.course_id')
            ->join('products as p', 'p.id', '=', 'pc.product_id')
            ->where('pc.product_id', $product)->where('p.environment_id', $space)
            ->where('c.environment_id', $space)->whereNull('c.deleted_at')->pluck('c.template_id');
        if ($courses->isEmpty() || $courses->contains(null)) {
            return false;
        }

        $activities = DB::table('activities as a')->join('blocks as b', 'b.id', '=', 'a.block_id')
            ->join('templates as t', 't.id', '=', 'b.template_id')
            ->leftJoin('text_contents as tc', 'tc.activity_id', '=', 'a.id')
            ->whereIn('t.id', $courses)->where('t.environment_id', $space)
            ->get(['a.type','tc.content','tc.format']);
        if ($activities->isEmpty()) {
            return false;
        }

        return $activities->every(static fn ($row) => $row->type === 'text'
            && $row->format === 'plain'
            && is_string($row->content)
            && ! preg_match('~[<>]|https?:|www\.|//|data:~i', $row->content));
    }
}
