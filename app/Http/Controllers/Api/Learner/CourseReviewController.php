<?php

namespace App\Http\Controllers\Api\Learner;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\ProductReview;
use App\Support\Tenancy\EnvironmentContext;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CourseReviewController extends Controller
{
    public function show(Request $request, int $id): JsonResponse
    {
        [$course, $enrollment] = $this->context($request, $id);
        $milestone = $this->milestone($course, $enrollment);
        $products = $milestone > 0 ? $this->products($course)->orderBy('products.id')->get(['products.id', 'products.name']) : collect();
        $reviewed = $products->isNotEmpty() && $this->hasReviewed($request, $course, $products->pluck('id')->all());

        return response()->json([
            'milestone' => ! $reviewed && $products->isNotEmpty() ? $milestone : 0,
            'products' => $reviewed ? [] : $products->map(fn ($product) => ['id' => $product->id, 'name' => $product->name]),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        [$course, $enrollment] = $this->context($request, $id);
        $data = $request->validate([
            'product_id' => 'required|integer|min:1',
            'rating' => 'required|integer|between:1,5',
            'comment' => 'required|string|min:10|max:1500',
        ]);

        return DB::transaction(function () use ($request, $course, $enrollment, $data) {
            // Serialize submissions for this course and for the selected product
            // (which may itself include other courses).
            Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $product = $this->products($course)->where('products.id', $data['product_id'])
                ->lockForUpdate()->firstOrFail();
            abort_unless($this->milestone($course, $enrollment->fresh()) > 0, 409);
            $products = $this->products($course)->pluck('products.id')->all();
            if ($this->hasReviewed($request, $course, $products)) {
                return response()->json(['status' => 'already_reviewed'], 200, ['Cache-Control' => 'private, no-store']);
            }

            $review = new ProductReview;
            $review->environment_id = $course->environment_id;
            $review->product_id = $product->id;
            $review->user_id = $request->user()->id;
            $review->name = $request->user()->name;
            $review->email = mb_strtolower(trim($request->user()->email));
            $review->rating = (int) $data['rating'];
            $review->comment = trim($data['comment']);
            $review->status = 'pending';
            $review->save();

            return response()->json(['status' => 'pending'], 202, ['Cache-Control' => 'private, no-store']);
        }, 3);
    }

    /** @return array{Course, Enrollment} */
    private function context(Request $request, int $courseId): array
    {
        $context = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE);
        $environmentId = $context instanceof EnvironmentContext ? $context->environment?->id : null;
        abort_unless($environmentId, 404);

        $enrollment = Enrollment::query()->where('environment_id', $environmentId)
            ->where('user_id', $request->user()->id)->where('course_id', $courseId)
            ->whereIn('status', [Enrollment::STATUS_ENROLLED, Enrollment::STATUS_IN_PROGRESS, Enrollment::STATUS_COMPLETED, 'active'])
            ->where('is_provisional', false)->latest('id')->firstOrFail();
        $course = Course::query()->where('environment_id', $environmentId)
            ->whereNotNull('template_id')->findOrFail($courseId);

        return [$course, $enrollment];
    }

    private function milestone(Course $course, ?Enrollment $enrollment): int
    {
        if (! $enrollment || $enrollment->is_provisional
            || ! in_array(Enrollment::normalizeStatus($enrollment->status), [
                Enrollment::STATUS_ENROLLED, Enrollment::STATUS_IN_PROGRESS, Enrollment::STATUS_COMPLETED,
            ], true)) {
            return 0;
        }

        $activities = Activity::query()->whereHas('block', fn ($query) => $query->where('template_id', $course->template_id));
        $total = (clone $activities)->count();
        if ($total === 0) {
            return 0;
        }

        // Count confirmed completions only, once per activity in this course.
        $completed = $enrollment->activityCompletions()->where('status', 'completed')
            ->whereIn('activity_id', $activities->select('activities.id'))->distinct()->count('activity_id');

        return $completed === $total ? 100 : ($completed * 2 >= $total ? 50 : 0);
    }

    private function products(Course $course)
    {
        return $course->products()->where('products.environment_id', $course->environment_id)
            ->where('products.status', 'active');
    }

    private function hasReviewed(Request $request, Course $course, array $products): bool
    {
        $user = $request->user();

        return ProductReview::query()->where('environment_id', $course->environment_id)
            ->whereIn('product_id', $products)
            ->where(fn ($query) => $query->where('user_id', $user->id)
                ->orWhere('email', mb_strtolower(trim($user->email))))
            ->exists();
    }
}
