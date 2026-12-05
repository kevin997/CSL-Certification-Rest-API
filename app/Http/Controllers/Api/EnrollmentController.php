<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAcademyStaff;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnvironmentUser;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * @OA\Schema(
 *     schema="Enrollment",
 *     required={"user_id", "course_id", "status"},
 *     @OA\Property(property="id", type="integer", format="int64", example=1),
 *     @OA\Property(property="user_id", type="integer", format="int64", example=1),
 *     @OA\Property(property="course_id", type="integer", format="int64", example=1),
 *     @OA\Property(property="status", type="string", enum={"active", "completed", "expired", "cancelled"}, example="active"),
 *     @OA\Property(property="enrollment_date", type="string", format="date-time"),
 *     @OA\Property(property="completion_date", type="string", format="date-time", nullable=true),
 *     @OA\Property(property="expires_at", type="string", format="date-time", nullable=true),
 *     @OA\Property(property="notes", type="string", nullable=true),
 *     @OA\Property(property="created_at", type="string", format="date-time"),
 *     @OA\Property(property="updated_at", type="string", format="date-time"),
 *     @OA\Property(
 *         property="user",
 *         type="object",
 *         @OA\Property(property="id", type="integer", format="int64", example=1),
 *         @OA\Property(property="name", type="string", example="John Doe"),
 *         @OA\Property(property="email", type="string", format="email", example="john@example.com")
 *     ),
 *     @OA\Property(
 *         property="course",
 *         type="object",
 *         @OA\Property(property="id", type="integer", format="int64", example=1),
 *         @OA\Property(property="title", type="string", example="Introduction to CSL Certification"),
 *         @OA\Property(property="status", type="string", example="published")
 *     )
 * )
 */

class EnrollmentController extends Controller
{
    /**
     * Display a listing of the enrollments.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'course_id' => 'nullable|integer|exists:courses,id',
            'user_id' => 'nullable|integer|exists:users,id',
            'status' => 'nullable|string|in:enrolled,in-progress,completed,dropped,cancelled,expired,active',
            'sort_by' => 'nullable|string|in:created_at,updated_at,expires_at',
            'sort_order' => 'nullable|string|in:asc,desc',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $environmentId = $request->attributes->get(EnsureAcademyStaff::ACADEMY_ID);

        $query = Enrollment::query();

        // Apply environment filter
        $query->where('environment_id', $environmentId);

        // Eager load course with its template and user
        $query->with(['course' => function ($query) {
            $query->with('template');
        }, 'user:id,name,email,profile_photo_path']);

        // Apply course filter
        if ($request->has('course_id')) {
            $query->where('course_id', $request->input('course_id'));
        }

        // Apply user filter
        if ($request->has('user_id')) {
            // Only allow admins or the user themselves to filter by user_id
            if (Auth::id() != $request->input('user_id') && !Auth::user()->isAdmin()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'You do not have permission to view enrollments for other users',
                ], Response::HTTP_FORBIDDEN);
            }
            $query->where('user_id', $request->input('user_id'));
        }

        // Apply status filter
        if ($request->has('status')) {
            $query->where('status', Enrollment::normalizeStatus($request->input('status')));
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = $request->input('sort_order', 'desc');
        $query->orderBy($sortBy, $sortOrder);

        $perPage = $request->input('per_page', 15);
        $page = LengthAwarePaginator::resolveCurrentPage();
        $enrollments = $query->get();

        if (!$request->filled('course_id') && !$request->filled('status')) {
            $enrolledUserIds = $enrollments->pluck('user_id')->filter()->unique()->values();

            $environmentUsers = EnvironmentUser::where('environment_id', $environmentId)
                ->when($request->filled('user_id'), function ($query) use ($request) {
                    $query->where('user_id', $request->input('user_id'));
                })
                ->when($enrolledUserIds->isNotEmpty(), function ($query) use ($enrolledUserIds) {
                    $query->whereNotIn('user_id', $enrolledUserIds);
                })
                ->with('user:id,name,email,profile_photo_path')
                ->get()
                ->map(function (EnvironmentUser $environmentUser) {
                    return [
                        'id' => 'environment-user-' . $environmentUser->id,
                        'course_id' => null,
                        'user_id' => (string) $environmentUser->user_id,
                        'user' => $environmentUser->user,
                        'course' => null,
                        'status' => Enrollment::STATUS_ENROLLED,
                        'progress_percentage' => 0,
                        'created_at' => $environmentUser->created_at,
                        'updated_at' => $environmentUser->updated_at,
                        'enrolled_at' => $environmentUser->joined_at ?? $environmentUser->created_at,
                        'completed_at' => null,
                        'last_activity_at' => null,
                        'is_environment_member_only' => true,
                    ];
                });

            $enrollments = $enrollments->concat($environmentUsers);
        }

        $enrollments = $enrollments->sortBy($sortBy, SORT_REGULAR, $sortOrder === 'desc')->values();

        $paginatedEnrollments = new LengthAwarePaginator(
            $enrollments->forPage($page, $perPage)->values(),
            $enrollments->count(),
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]
        );
        $paginatedEnrollments->appends($request->query());

        return response()->json([
            'status' => 'success',
            'data' => $paginatedEnrollments,
        ]);
    }

    /**
     * Store a newly created enrollment in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'course_id' => 'required|integer|exists:courses,id',
            'user_id' => 'nullable|integer|exists:users,id',
            'status' => 'nullable|string|in:enrolled,in-progress,completed,dropped,cancelled,expired,active',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Determine user_id (default to current user if not specified)
        $userId = $request->input('user_id', Auth::id());

        // Check if user has permission to create enrollment for another user
        if ($userId != Auth::id() && !Auth::user()->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have permission to enroll other users',
            ], Response::HTTP_FORBIDDEN);
        }

        // Check if course exists and is published
        $course = Course::findOrFail($request->course_id);
        if ($course->status !== 'published' && !Auth::user()->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot enroll in an unpublished course',
            ], Response::HTTP_BAD_REQUEST);
        }

        // Check if enrollment already exists
        $existingEnrollment = Enrollment::where('course_id', $request->course_id)
            ->where('user_id', $userId)
            ->first();

        if ($existingEnrollment) {
            return response()->json([
                'status' => 'error',
                'message' => 'User is already enrolled in this course',
                'data' => $existingEnrollment,
            ], Response::HTTP_CONFLICT);
        }

        // Check enrollment limit if applicable
        if ($course->enrollment_limit) {
            $currentEnrollments = Enrollment::where('course_id', $request->course_id)->count();
            if ($currentEnrollments >= $course->enrollment_limit) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Course enrollment limit has been reached',
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        // Create enrollment
        $enrollment = new Enrollment();
        $enrollment->course_id = $request->course_id;
        $enrollment->user_id = $userId;
        $enrollment->status = Enrollment::normalizeStatus($request->input('status')) ?? Enrollment::STATUS_ENROLLED;
        $enrollment->expires_at = $request->expires_at;
        $enrollment->notes = $request->notes;
        $enrollment->enrolled_by = Auth::id();
        $enrollment->save();

        // Initialize activity completion records for this enrollment
        $this->initializeActivityCompletionRecords($enrollment);

        return response()->json([
            'status' => 'success',
            'message' => 'Enrollment created successfully',
            'data' => $enrollment,
        ], Response::HTTP_CREATED);
    }

    /**
     * Display the specified enrollment.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        $enrollment = Enrollment::with(['course', 'user', 'activityCompletions'])->findOrFail($id);

        // Check if user has permission to view this enrollment
        if ($enrollment->user_id !== Auth::id() && !Auth::user()->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have permission to view this enrollment',
            ], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'data' => $enrollment,
        ]);
    }

    /**
     * Update the specified enrollment in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        $enrollment = Enrollment::findOrFail($id);

        // Check if user has permission to update this enrollment
        if (!Auth::user()->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have permission to update this enrollment',
            ], Response::HTTP_FORBIDDEN);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'string|in:enrolled,in-progress,completed,dropped,cancelled,expired,active',
            'expires_at' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Update enrollment fields
        if ($request->has('status')) $enrollment->status = Enrollment::normalizeStatus($request->status);
        if ($request->has('expires_at')) $enrollment->expires_at = $request->expires_at;
        if ($request->has('notes')) $enrollment->notes = $request->notes;
        $enrollment->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Enrollment updated successfully',
            'data' => $enrollment,
        ]);
    }

    /**
     * Remove the specified enrollment from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        $enrollment = Enrollment::findOrFail($id);

        // Check if user has permission to delete this enrollment
        if (!Auth::user()->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have permission to delete this enrollment',
            ], Response::HTTP_FORBIDDEN);
        }

        // Delete enrollment
        $enrollment->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Enrollment deleted successfully',
        ]);
    }

    /**
     * Get enrollments for the current user.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function myEnrollments(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'nullable|string|in:enrolled,in-progress,completed,dropped,cancelled,expired,active',
            'sort_by' => 'nullable|string|in:created_at,updated_at,expires_at',
            'sort_order' => 'nullable|string|in:asc,desc',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $query = Enrollment::where('user_id', Auth::id());

        // Apply status filter
        if ($request->has('status')) {
            $query->where('status', Enrollment::normalizeStatus($request->input('status')));
        }

        // Apply sorting
        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = $request->input('sort_order', 'desc');
        $query->orderBy($sortBy, $sortOrder);

        // Apply pagination
        $perPage = $request->input('per_page', 15);
        $enrollments = $query->with('course')->paginate($perPage);
        $periods = app(\App\Services\Learner\PaidCoursePeriods::class);
        $enrollments->through(function (Enrollment $enrollment) use ($periods) {
            if ($enrollment->subscription_only || $enrollment->is_provisional) {
                $allowed = $enrollment->course && $periods->allowsTemplate(
                    (int) $enrollment->environment_id, (int) $enrollment->user_id,
                    (int) $enrollment->course->template_id, (int) $enrollment->course_id
                );
                if ($allowed || $enrollment->subscription_only) {
                    $enrollment->setAttribute('learning_access', $allowed ? 'allowed' : 'subscription_renewal_required');
                }
            }
            return $enrollment;
        });

        return response()->json([
            'status' => 'success',
            'data' => $enrollments,
        ]);
    }

    /**
     * Get enrollments for a specific course.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $courseId
     * @return \Illuminate\Http\Response
     */
    public function courseEnrollments(Request $request, $courseId)
    {
        $course = Course::findOrFail($courseId);

        // Check if user has permission to view enrollments for this course
        if ($course->created_by !== Auth::id() && !Auth::user()->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have permission to view enrollments for this course',
            ], Response::HTTP_FORBIDDEN);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'nullable|string|in:enrolled,in-progress,completed,dropped,cancelled,expired,active',
            'sort_by' => 'nullable|string|in:created_at,updated_at,expires_at',
            'sort_order' => 'nullable|string|in:asc,desc',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $query = Enrollment::where('course_id', $courseId);

        // Apply status filter
        if ($request->has('status')) {
            $query->where('status', Enrollment::normalizeStatus($request->input('status')));
        }

        // Apply sorting
        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = $request->input('sort_order', 'desc');
        $query->orderBy($sortBy, $sortOrder);

        // Apply pagination
        $perPage = $request->input('per_page', 15);
        $enrollments = $query->with('user')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $enrollments,
        ]);
    }

    /**
     * Initialize activity completion records for a new enrollment.
     *
     * @param  \App\Models\Enrollment  $enrollment
     * @return void
     */
    private function initializeActivityCompletionRecords($enrollment)
    {
        $course = Course::with('sections.activities')->findOrFail($enrollment->course_id);

        foreach ($course->sections as $section) {
            foreach ($section->activities as $activity) {
                $enrollment->activityCompletions()->create([
                    'course_activity_id' => $activity->id,
                    'status' => 'not_started',
                    'is_completed' => false,
                ]);
            }
        }
    }
}
