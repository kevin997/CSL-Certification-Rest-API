<?php

namespace App\Http\Controllers\Api\Learner;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\ActivityCompletion;
use App\Models\Activity;
use App\Models\VideoContent;
use App\Support\Tenancy\EnvironmentContext;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class EnrollmentController extends Controller
{
    /**
     * Get all enrollments for the authenticated learner
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $environmentId = session('current_environment_id');
        
        $enrollments = Enrollment::where('user_id', $user->id)
            ->where('environment_id', $environmentId)
            ->with(['course', 'activityCompletions'])
            ->orderBy('enrolled_at', 'desc')
            ->paginate($request->input('per_page', 10));
        
        return response()->json([
            'status' => 'success',
            'data' => $enrollments,
        ]);
    }
    
    /**
     * Get a specific enrollment
     * 
     * @param Request $request
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function show(Request $request, $id)
    {
        $user = Auth::user();
        $environmentId = session('current_environment_id');
        
        $enrollment = Enrollment::where('id', $id)
            ->where('user_id', $user->id)
            ->where('environment_id', $environmentId)
            ->with(['course', 'activityCompletions'])
            ->firstOrFail();
        
        return response()->json([
            'status' => 'success',
            'data' => $enrollment,
        ]);
    }
    
    /**
     * Update activity completion status
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateActivityCompletion(Request $request)
    {
        $user = Auth::user();
        $environmentId = session('current_environment_id');
        
        $request->validate([
            'enrollment_id' => 'required|exists:enrollments,id',
            'activity_id' => 'required|exists:activities,id',
            'completed' => 'required|boolean',
            'score' => 'nullable|numeric|min:0|max:100',
            'time_spent' => 'nullable|numeric|min:0',
            'video_content_id' => 'nullable|integer|exists:video_contents,id',
            'submission_data' => 'nullable|json',
        ]);
        
        // Verify that the enrollment belongs to the user
        $enrollment = Enrollment::where('id', $request->input('enrollment_id'))
            ->where('user_id', $user->id)
            ->where('environment_id', $environmentId)
            ->firstOrFail();
        
        $activity = Activity::findOrFail($request->input('activity_id'));
        $progressPercentage = $request->input('completed') ? 100 : 0;
        $completionData = null;
        $isVideoSegmentUpdate = $activity->type->value === 'video' && $request->filled('video_content_id');

        if ($isVideoSegmentUpdate) {
            $video = VideoContent::where('activity_id', $activity->id)
                ->findOrFail($request->input('video_content_id'));

            $existingCompletion = ActivityCompletion::where('enrollment_id', $enrollment->id)
                ->where('activity_id', $activity->id)
                ->first();

            $completionData = $existingCompletion?->completion_data ?? [];
            $completedVideoIds = collect($completionData['completed_video_ids'] ?? [])
                ->push($video->id)
                ->unique()
                ->values()
                ->all();

            $totalVideos = max(VideoContent::where('activity_id', $activity->id)->count(), 1);
            $progressPercentage = round((count($completedVideoIds) / $totalVideos) * 100, 2);
            $completionData = [
                'completed_video_ids' => $completedVideoIds,
                'total_videos' => $totalVideos,
                'completed_videos' => count($completedVideoIds),
            ];
        }

        $isCompleted = $isVideoSegmentUpdate
            ? $progressPercentage >= 100
            : $request->input('completed');

        // Find or create activity completion record
        $activityCompletion = ActivityCompletion::updateOrCreate(
            [
                'enrollment_id' => $enrollment->id,
                'activity_id' => $request->input('activity_id'),
            ],
            [
                'status' => $isCompleted ? 'completed' : 'in-progress',
                'progress_percentage' => $progressPercentage,
                'completion_data' => $completionData,
                'score' => $request->input('score'),
                'time_spent' => $request->input('time_spent'),
                //'submission_data' => $request->input('submission_data'),
                'completed_at' => $isCompleted ? now() : null,
            ]
        );
        
        // Update enrollment progress
        $this->updateEnrollmentProgress($enrollment);
        
        return response()->json([
            'status' => 'success',
            'data' => $activityCompletion,
            'enrollment' => $enrollment->fresh(),
        ]);
    }
    
    /**
     * Replay a completion from an enrolled learner's Study Room outbox.
     * Only ordinary reading activities are allowed; no grades or answers come from the client.
     */
    public function replayReadingCompletion(Request $request)
    {
        $input = $request->validate([
            'enrollment_id' => 'required|integer|min:1',
            'activity_id' => 'required|integer|min:1',
            'event_id' => 'required|uuid',
        ]);
        // The current request must have resolved a tenant. A stale session or
        // an environment_id in the payload is not an authorization boundary.
        $context = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE);
        $environmentId = $context instanceof EnvironmentContext ? (int) $context->environment?->id : 0;
        abort_unless($environmentId > 0, 404);
        // A rollout pause is temporary; older open tabs must keep their queued work.
        abort_unless(config('services.study_room_replay.enabled') === true, 503);

        return DB::transaction(function () use ($request, $input, $environmentId) {
            // Serialize retries and concurrent tabs for one enrollment, and recheck access on every replay.
            $enrollment = Enrollment::whereKey($input['enrollment_id'])
                ->where('user_id', $request->user()->id)
                ->where('environment_id', $environmentId)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless(!$enrollment->is_provisional && in_array(Enrollment::normalizeStatus($enrollment->status), [
                Enrollment::STATUS_ENROLLED, Enrollment::STATUS_IN_PROGRESS, Enrollment::STATUS_COMPLETED,
            ], true), 403);
            $course = $enrollment->course;
            abort_unless($course && (int) $course->environment_id === $environmentId && $course->template_id, 404);

            $activity = Activity::whereKey($input['activity_id'])
                ->whereHas('block', fn ($query) => $query->where('template_id', $course->template_id))
                ->firstOrFail();
            $isText = $activity->type->value === 'text' && $activity->textContent()->exists();
            $isLesson = $activity->type->value === 'lesson'
                && $activity->lessonContent()->whereDoesntHave('questions')->exists();
            abort_unless($isText || $isLesson, 422, 'Only ordinary reading activities can be synced offline.');

            $receipt = [
                'enrollment_id' => $enrollment->id,
                'activity_id' => $activity->id,
                'event_id' => strtolower($input['event_id']),
            ];
            // InnoDB repeatable-read can already have a snapshot before the
            // enrollment lock (for example from tenant resolution). Read the
            // current receipt and completion under the same lock, not that snapshot.
            $alreadyHandled = DB::table('study_room_completion_receipts')->where($receipt)
                ->lockForUpdate()->first(['event_id']) !== null;
            $completion = ActivityCompletion::withTrashed()->where('enrollment_id', $enrollment->id)
                ->where('activity_id', $activity->id)->lockForUpdate()->first();

            if ($completion?->trashed() || ($alreadyHandled && $completion?->status !== 'completed')) {
                // An intentional reset after the first ack wins over a delayed duplicate.
                abort(409, 'This completion was already handled and was later changed.');
            }

            if (!$alreadyHandled) {
                if ($completion?->status !== 'completed') {
                    $completion ??= new ActivityCompletion([
                        'enrollment_id' => $enrollment->id,
                        'activity_id' => $activity->id,
                    ]);
                    $completion->fill([
                        'status' => 'completed',
                        'progress_percentage' => 100,
                        'completed_at' => now(),
                        'score' => $completion->score ?? 100,
                    ])->save();
                    $this->updateEnrollmentProgress($enrollment, currentRead: true);
                }
                DB::table('study_room_completion_receipts')->insert($receipt + ['created_at' => now()]);
            }

            return response()->json([
                'status' => 'success',
                'event_id' => $receipt['event_id'],
                'data' => $completion,
            ]);
        }, 3);
    }

    /**
     * Get activity completions for a specific enrollment
     * 
     * @param Request $request
     * @param int $enrollmentId
     * @return \Illuminate\Http\JsonResponse
     */
    public function getActivityCompletions(Request $request, $enrollmentId)
    {
        $user = Auth::user();
        $environmentId = session('current_environment_id');
        
        // Verify that the enrollment belongs to the user
        $enrollment = Enrollment::where('id', $enrollmentId)
            ->where('user_id', $user->id)
            ->where('environment_id', $environmentId)
            ->firstOrFail();
        
        $activityCompletions = ActivityCompletion::where('enrollment_id', $enrollment->id)
            ->get();
        
        return response()->json([
            'status' => 'success',
            'data' => $activityCompletions,
        ]);
    }

    /**
     * Get a specific activity completion for an enrollment
     * 
     * @param Request $request
     * @param int $enrollmentId
     * @param int $activityId
     * @return \Illuminate\Http\JsonResponse
     */
    public function getActivityCompletion(Request $request, $enrollmentId, $activityId)
    {
        $user = Auth::user();
        $environmentId = session('current_environment_id');
        
        // Verify that the enrollment belongs to the user
        $enrollment = Enrollment::where('id', $enrollmentId)
            ->where('user_id', $user->id)
            ->where('environment_id', $environmentId)
            ->firstOrFail();
        
        // Find the activity completion record
        $activityCompletion = ActivityCompletion::where('enrollment_id', $enrollment->id)
            ->where('activity_id', $activityId)
            ->first();
        
        if (!$activityCompletion) {
            // Return empty completion data if not found
            return response()->json([
                'status' => 'success',
                'data' => [
                    'enrollment_id' => $enrollmentId,
                    'activity_id' => $activityId,
                    'completed' => false,
                    'score' => 0,
                    'time_spent' => 0,
                    'completed_at' => null,
                ],
            ]);
        }
        
        return response()->json([
            'status' => 'success',
            'data' => $activityCompletion,
        ]);
    }
    
    /**
     * Reset a specific activity completion for an enrollment
     * 
     * @param Request $request
     * @param int $enrollmentId
     * @param int $activityId
     * @return \Illuminate\Http\JsonResponse
     */
    public function resetActivityCompletion(Request $request, $enrollmentId, $activityId)
    {
        $user = Auth::user();
        $environmentId = session('current_environment_id');
        
        // Verify that the enrollment belongs to the user
        $enrollment = Enrollment::where('id', $enrollmentId)
            ->where('user_id', $user->id)
            ->where('environment_id', $environmentId)
            ->firstOrFail();
        
        // Find and delete the activity completion record
        $activityCompletion = ActivityCompletion::where('enrollment_id', $enrollment->id)
            ->where('activity_id', $activityId)
            ->first();
        
        if ($activityCompletion) {
            // Reset the completion status
            $activityCompletion->update([
                'status' => 'in-progress',
                'progress_percentage' => 0,
                'completion_data' => null,
                'score' => 0,
                'time_spent' => 0,
                'completed_at' => null,
            ]);
            
            // Update enrollment progress
            $this->updateEnrollmentProgress($enrollment);
            
            return response()->json([
                'status' => 'success',
                'message' => 'Activity completion reset successfully',
                'data' => $activityCompletion,
                'enrollment' => $enrollment->fresh(),
            ]);
        }
        
        return response()->json([
            'status' => 'success',
            'message' => 'No activity completion found to reset',
        ]);
    }
    
    
    /**
     * Update enrollment progress based on activity completions
     * 
     * @param Enrollment $enrollment
     * @return void
     */
    private function updateEnrollmentProgress(Enrollment $enrollment, bool $currentRead = false)
    {
        // Get all activities in the course
        $course = $enrollment->course;
        $template = $course->template;
        
        if (!$template) {
            return;
        }
        
        $activityCount = 0;
        $template->load(['blocks.activities']);
        
        foreach ($template->blocks as $block) {
            $activityCount += $block->activities->count();
        }
        
        // Get completed activities
        $completions = ActivityCompletion::where('enrollment_id', $enrollment->id);
        if ($currentRead) {
            $completions->lockForUpdate();
        }
        $completedCount = $completions->get()
            ->sum(function (ActivityCompletion $completion) {
                if ($completion->status === 'completed') {
                    return 1;
                }

                return min(max((float) $completion->progress_percentage, 0), 100) / 100;
            });
        
        // Calculate progress percentage
        $progressPercentage = $activityCount > 0 ? ($completedCount / $activityCount) * 100 : 0;
        
        // Update enrollment
        $enrollment->progress_percentage = $progressPercentage;
        $enrollment->last_activity_at = now();
        
        // If all activities are completed, mark the course as completed
        if ($progressPercentage >= 100) {
            $enrollment->status = Enrollment::STATUS_COMPLETED;
            $enrollment->completed_at = now();
        } else {
            $enrollment->status = Enrollment::STATUS_IN_PROGRESS;
        }
        
        $enrollment->save();
    }
}
