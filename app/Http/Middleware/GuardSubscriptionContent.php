<?php

namespace App\Http\Middleware;

use App\Models\Enrollment;
use App\Services\Learner\SubscriptionContentGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class GuardSubscriptionContent
{
    public function handle(Request $request, Closure $next, string $resource, string $parameter)
    {
        $space = (int) Enrollment::detectEnvironmentId();
        $user = $request->user();
        $id = match ($parameter) {
            'input_course' => $request->input('course_id'),
            'input_enrollment' => $request->input('enrollment_id'),
            default => $request->route($parameter),
        };
        abort_unless($space && $user, 403);
        abort_unless(is_int($id) || is_string($id), 404);

        $course = match ($resource) {
            'course' => DB::table('courses')->where('environment_id', $space)->whereNull('deleted_at')
                ->where(is_numeric($id) ? 'id' : 'slug', $id)->first(['id','template_id']),
            'section', 'enrollment' => DB::table(($resource === 'section' ? 'course_sections' : 'enrollments').' as r')
                ->join('courses as c', 'c.id', '=', 'r.course_id')->where('c.environment_id', $space)
                ->whereNull('c.deleted_at')->where('r.id', $id)->first(['c.id','c.template_id']),
            default => null,
        };

        $contentLocation = match ($resource) {
            'quiz' => ['quiz_contents', null, null],
            'quiz_submission' => ['quiz_contents', 'quiz_submissions', 'quiz_content_id'],
            'feedback' => ['feedback_contents', null, null],
            'feedback_submission' => ['feedback_contents', 'feedback_submissions', 'feedback_content_id'],
            'lesson' => ['lesson_contents', null, null],
            'certificate' => ['certificate_contents', null, null],
            default => null,
        };
        if ($contentLocation !== null) {
            [$table, $submission, $key] = $contentLocation;
            $id = $submission ? DB::table($submission)->where('id', $id)->value($key) : $id;
            $id = DB::table($table)->where('id', $id)->value('activity_id');
            $resource = 'activity';
        }
        $template = match ($resource) {
            'template' => DB::table('templates')->where('environment_id', $space)->where('id', $id)->value('id'),
            'block' => DB::table('blocks as b')->join('templates as t','t.id','=','b.template_id')
                ->where('t.environment_id', $space)->where('b.id', $id)->value('t.id'),
            'activity' => DB::table('activities as a')->join('blocks as b','b.id','=','a.block_id')
                ->join('templates as t','t.id','=','b.template_id')->where('t.environment_id', $space)
                ->where('a.id', $id)->value('t.id'),
            default => $course?->template_id,
        };

        abort_if(! $template && in_array($resource, ['activity','block','template'], true), 404);
        if ($template) {
            $policy = app(SubscriptionContentGuard::class);
            $courseId = $course ? (int) $course->id : null;
            if ($policy->protected($space, (int) $template, $courseId)) {
                // A paid period is access, not permission to turn self-enrollment into a permanent grant.
                if ($parameter === 'input_course') {
                    return response()->json(['code' => 'subscription_checkout_required'], 403);
                }
                if (! $policy->allows($user, $space, (int) $template, $courseId)) {
                    return response()->json(['code' => 'subscription_renewal_required'], 403);
                }
                $request->attributes->set('authorized_subscription_template', (int) $template);
            }
        }
        return $next($request);
    }
}
