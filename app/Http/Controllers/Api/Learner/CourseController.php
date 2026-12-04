<?php

namespace App\Http\Controllers\Api\Learner;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Services\Learner\CoursePaymentCards;
use App\Models\Enrollment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CourseController extends Controller
{
    /**
     * Get all courses that the authenticated learner is enrolled in
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request, CoursePaymentCards $cards)
    {
        $user = Auth::user();
        $environmentId = session('current_environment_id');

        // Optimized query with proper indexing and selective loading
        $courses = Course::select(['id', 'title', 'description', 'created_at', 'environment_id', 'template_id'])
            ->where(function ($query) use ($user, $environmentId, $cards) {
                $query->whereHas('enrollments', fn ($q) => $q->where('user_id', $user->id)->where('environment_id', $environmentId))
                    ->orWhereIn('courses.id', $cards->pendingCourseIds($user->id, (int) $environmentId));
            })
            ->where('environment_id', $environmentId)
            ->with([
                'enrollments' => function ($query) use ($user, $environmentId) {
                    $query->select(['id', 'course_id', 'user_id', 'enrolled_at', 'progress_percentage', 'status', 'is_provisional', 'sales_form_id'])
                        ->where('user_id', $user->id)->where('environment_id', $environmentId);
                },
                'template' => function ($query) {
                    $query->select(['id', 'title', 'description']);
                },
            ])
            ->orderBy('created_at', 'desc')
            ->paginate($request->input('per_page', 10));

        $records = $cards->records($user->id, (int) $environmentId, $courses->getCollection()->pluck('id'));
        foreach ($courses as $course) {
            $course->payment_access = $cards->forCourse($course->enrollments, $records->get($course->id, collect()));
        }

        return response()->json([
            'status' => 'success',
            'data' => $courses,
        ]);
    }
    
    /**
     * Get a specific course that the learner is enrolled in
     * 
     * @param Request $request
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function show(Request $request, $id)
    {
        $user = Auth::user();
        $environmentId = session('current_environment_id');

        // Optimized single query with caching considerations
        $course = Course::select(['id', 'title', 'description', 'environment_id', 'template_id'])
            ->where('id', $id)
            ->where('environment_id', $environmentId)
            ->whereHas('enrollments', function ($query) use ($user) {
                $query->where('user_id', $user->id);
            })
            ->with([
                'enrollments' => function ($query) use ($user) {
                    $query->select(['id', 'course_id', 'user_id', 'enrolled_at', 'progress_percentage', 'is_provisional', 'sales_form_id'])
                        ->where('user_id', $user->id)
                        ->with([
                            'activityCompletions' => function ($q) {
                                $q->select(['id', 'enrollment_id', 'activity_id', 'completed_at']);
                            }
                        ]);
                },
                'template' => function($query) {
                    $query->select(['id', 'title', 'description'])
                        ->with(['blocks' => function($q) {
                            $q->select(['id', 'template_id', 'title', 'description', 'title_html', 'description_html', 'order'])
                                ->orderBy('order')
                                ->with(['activities' => function($a) {
                                    $a->select(['id', 'block_id', 'title', 'description', 'title_html', 'description_html', 'type', 'order'])
                                        ->orderBy('order');
                                }]);
                        }]);
                }
            ])
            ->firstOrFail();

        // Optimized progress calculation using collection methods
        $enrollment = $course->enrollments->first();

        // Provisional (Sales Form) access: restrict visible blocks/activities to the
        // trainer-authorized set until the related order(s) are completed.
        $course->is_provisional_access = false;
        if ($enrollment && $enrollment->is_provisional && $enrollment->sales_form_id && $course->template) {
            $course->is_provisional_access = true;
            $this->applyProvisionalAccessFilter($course, (int) $enrollment->sales_form_id);
        }

        $activityCount = 0;
        $completedCount = 0;

        if ($course->template && $course->template->blocks) {
            $activityCount = $course->template->blocks->sum(function ($block) {
                return $block->activities ? $block->activities->count() : 0;
            });
        }

        if ($enrollment && $enrollment->activityCompletions) {
            $completedCount = $enrollment->activityCompletions->count();
        }

        $progressPercentage = $activityCount > 0 ? round(($completedCount / $activityCount) * 100, 2) : 0;
        
        // Update enrollment progress
        if ($enrollment) {
            $enrollment->progress_percentage = $progressPercentage;
            $enrollment->last_activity_at = now();
            $enrollment->save();
        }
        
        $course->progress = [
            'total_activities' => $activityCount,
            'completed_activities' => $completedCount,
            'percentage' => $progressPercentage,
        ];
        
        return response()->json([
            'status' => 'success',
            'data' => $course,
        ]);
    }

    /**
     * Filter a course's loaded template blocks/activities down to the set of
     * blocks/activities authorized for provisional (pre-payment) access via the
     * given sales form.
     */
    private function applyProvisionalAccessFilter(Course $course, int $salesFormId): void
    {
        $rules = \App\Models\SalesFormAccessBlock::where('sales_form_id', $salesFormId)
            ->where('course_id', $course->id)
            ->get();

        // Block-level grants (block authorized, no specific activity) vs activity-level grants.
        $authorizedBlockIds = $rules->whereNull('activity_id')->whereNotNull('block_id')->pluck('block_id')->all();
        $authorizedActivityIds = $rules->whereNotNull('activity_id')->pluck('activity_id')->all();

        $blocks = $course->template->blocks ?? collect();

        $filtered = $blocks->filter(function ($block) use ($authorizedBlockIds, $authorizedActivityIds) {
            $blockAuthorized = in_array($block->id, $authorizedBlockIds);
            $hasAuthorizedActivity = $block->activities
                && $block->activities->pluck('id')->intersect($authorizedActivityIds)->isNotEmpty();
            return $blockAuthorized || $hasAuthorizedActivity;
        })->map(function ($block) use ($authorizedBlockIds, $authorizedActivityIds) {
            // If the whole block is authorized, keep all activities; otherwise keep only authorized ones.
            if (!in_array($block->id, $authorizedBlockIds) && $block->activities) {
                $block->setRelation('activities', $block->activities->whereIn('id', $authorizedActivityIds)->values());
            }
            return $block;
        })->values();

        $course->template->setRelation('blocks', $filtered);
    }
}
