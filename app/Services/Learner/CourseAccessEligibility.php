<?php

declare(strict_types=1);

namespace App\Services\Learner;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Environment;
use App\Models\EnvironmentUser;
use App\Models\User;
use App\Scopes\EnvironmentScope;

/** Verify the exact live grant every time; roster membership alone is not authorization. */
final readonly class CourseAccessEligibility
{
    public function __construct(private PaidCoursePeriods $periods) {}

    public function allows(int $space, int $instructor, int $learner, int $course, int $enrollment): bool
    {
        if ($instructor === $learner || min($space, $instructor, $learner, $course, $enrollment) < 1
            || ! Environment::query()->whereKey($space)->where('is_active', true)->exists()) {
            return false;
        }

        $actor = User::query()->find($instructor);
        $target = User::query()->find($learner);
        if (! $actor?->isTeacher() || ! $target?->isLearner()) {
            return false;
        }

        $courseModel = Course::withoutGlobalScope(EnvironmentScope::class)
            ->whereKey($course)->where('environment_id', $space)->where('created_by', $instructor)
            ->where('status', 'published')->first();

        if (! $courseModel || ! $courseModel->template()->withoutGlobalScope(EnvironmentScope::class)->where('environment_id', $space)->exists()) {
            return false;
        }

        $teacherRole = EnvironmentUser::query()->where('environment_id', $space)
            ->where('user_id', $instructor)->value('role');
        if (! in_array($teacherRole, ['owner', UserRole::INDIVIDUAL_TEACHER->value, UserRole::COMPANY_TEACHER->value], true)
            || ($teacherRole === 'owner' && ! Environment::query()->whereKey($space)->where('owner_id', $instructor)->exists())
            || ! EnvironmentUser::query()->where('environment_id', $space)->where('user_id', $learner)
                ->where('role', UserRole::LEARNER->value)->exists()
            || Environment::query()->whereKey($space)->where('owner_id', $learner)->exists()) {
            return false;
        }

        $grant = Enrollment::withoutGlobalScope(EnvironmentScope::class)
            ->whereKey($enrollment)->where('environment_id', $space)->where('user_id', $learner)->where('course_id', $course)
            ->where('is_provisional', false)
            ->whereIn('status', [Enrollment::STATUS_ENROLLED, Enrollment::STATUS_IN_PROGRESS, Enrollment::STATUS_COMPLETED, 'active'])
            ->first();

        if (! $grant || $grant->getAttribute('subscription_only') === null) {
            return false;
        }

        return ! (bool) $grant->getAttribute('subscription_only')
            || $this->periods->allowsTemplate($space, $learner, (int) $courseModel->template_id, $course);
    }
}
