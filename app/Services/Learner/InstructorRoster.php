<?php

namespace App\Services\Learner;

use App\Models\Enrollment;
use App\Models\EnvironmentUser;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class InstructorRoster
{
    /** Query options are validated by EnrollmentController. Paginate identities before loading related models. */
    public function page(int $space, array $filters): LengthAwarePaginator
    {
        $search = trim($filters['search'] ?? '');
        $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $userMatch = fn ($query) => $query->where(function ($q) use ($pattern) {
            $q->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("email LIKE ? ESCAPE '!'", [$pattern]);
        });
        $enrollments = Enrollment::query()->where('environment_id', $space);
        $real = (clone $enrollments)
            ->when($filters['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($filters['course_id'] ?? null, fn ($q, $id) => $q->where('course_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', Enrollment::normalizeStatus($status)))
            ->when($search !== '', fn ($q) => $q->where(function ($q) use ($search, $pattern, $userMatch) {
                $q->whereHas('user', $userMatch)
                    ->orWhereHas('course', fn ($course) => $course->whereRaw("title LIKE ? ESCAPE '!'", [$pattern]))
                    ->orWhereRaw("status LIKE ? ESCAPE '!'", [$pattern]);
                if (ctype_digit($search)) {
                    $q->orWhere('id', $search);
                }
            }));

        $sort = $filters['sort_by'] ?? 'created_at';
        // Older installations advertised expires_at without an enrollment column.
        if ($sort === 'expires_at' && ! Schema::hasColumn('enrollments', 'expires_at')) {
            $sort = 'created_at';
        }
        $direction = $filters['sort_order'] ?? 'desc';
        $keys = $real->select(['id as row_id', "$sort as row_sort"])->selectRaw('0 AS member_only')->toBase();

        if (empty($filters['course_id']) && empty($filters['status'])) {
            $members = EnvironmentUser::query()->where('environment_id', $space)
                // Ignore search here: a non-matching enrollment is not a membership-only row.
                ->whereNotIn('user_id', (clone $enrollments)->whereNotNull('user_id')->select('user_id'))
                ->when($filters['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
                ->when($search !== '', fn ($q) => $q->where(function ($q) use ($userMatch, $search) {
                    $q->whereHas('user', $userMatch);
                    if (preg_match('/^environment-user-(\d+)$/iD', $search, $parts)) {
                        $q->orWhere('id', $parts[1]);
                    }
                }));
            // Same column order in both SELECTs.
            $members->select('id as row_id');
            $sort === 'expires_at' ? $members->selectRaw('NULL AS row_sort') : $members->addSelect("$sort as row_sort");
            $keys->unionAll($members->selectRaw('1 AS member_only')->toBase());
        }

        $page = DB::query()->fromSub($keys, 'roster')
            ->orderBy('row_sort', $direction)->orderBy('member_only')->orderBy('row_id', $direction)
            ->paginate((int) ($filters['per_page'] ?? 15), ['*'], 'page', (int) ($filters['page'] ?? 1));

        $ids = $page->getCollection();
        $rows = (clone $enrollments)->with(['course.template', 'user:id,name,email,profile_photo_path'])
            ->whereKey($ids->where('member_only', 0)->pluck('row_id')->all())->get()->keyBy('id');
        $members = EnvironmentUser::query()->where('environment_id', $space)->with('user:id,name,email,profile_photo_path')
            ->whereKey($ids->where('member_only', 1)->pluck('row_id')->all())->get()->keyBy('id');

        $page->setCollection($ids->map(function ($key) use ($rows, $members) {
            if (! $key->member_only) {
                return $rows->get($key->row_id);
            }
            $member = $members->get($key->row_id);
            if (! $member) {
                return null;
            }

            return [
                'id' => 'environment-user-'.$member->id, 'course_id' => null, 'user_id' => (string) $member->user_id,
                'user' => $member->user, 'course' => null, 'status' => Enrollment::STATUS_ENROLLED,
                'progress_percentage' => 0, 'created_at' => $member->created_at, 'updated_at' => $member->updated_at,
                'enrolled_at' => $member->joined_at ?? $member->created_at, 'completed_at' => null,
                'last_activity_at' => null, 'is_environment_member_only' => true,
            ];
        })->filter()->values());

        return $page;
    }
}
