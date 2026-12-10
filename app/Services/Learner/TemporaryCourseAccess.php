<?php

declare(strict_types=1);

namespace App\Services\Learner;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Transactional, purpose-limited store. No HTTP exposure or account/session mutation.
 * The future adapter must supply the verified tenant origin, step-up for the staff actor,
 * rate limiting, and host-only HttpOnly cookies for the two browser secrets.
 */
final readonly class TemporaryCourseAccess
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private CourseAccessEligibility $eligibility) {}

    public function start(int $space, string $host, int $now): array
    {
        $entry = CourseAccessChallenge::start($space, $host, $now);
        $challenge = $entry['challenge'];
        DB::table('temporary_course_access')->insert($challenge->record());

        return ['reference' => $challenge->reference, 'browser_secret' => $entry['browser_secret']];
    }

    public function approve(int $space, string $host, string $ref, int $actor, int $enrollment, int $learner, int $course, int $now): ?string
    {
        return DB::transaction(function () use ($space, $host, $ref, $actor, $enrollment, $learner, $course, $now): ?string {
            $q = $this->row($space, $host, $ref);
            $row = (clone $q)->lockForUpdate()->first();
            if (! $row || ! $this->eligibility->allows($space, $actor, $learner, $course, $enrollment)) {
                return null;
            }

            $entry = CourseAccessChallenge::fromRecord($row)->approve($space, $host, $actor, $enrollment, $learner, $course, $now);
            if (! $entry || $q->whereNull('issuer_id')->where('revoked', false)->update($entry['challenge']->record()) !== 1) {
                return null;
            }

            $this->audit($entry['challenge'], 'approved', $now);

            return $entry['approval_code'];
        });
    }

    public function redeem(int $space, string $host, string $ref, string $secret, string $code, int $now): ?string
    {
        return DB::transaction(function () use ($space, $host, $ref, $secret, $code, $now): ?string {
            $q = $this->row($space, $host, $ref)->whereNull('grant_expires')->where('revoked', false)
                ->where('approval_expires', '>', $now)->where('attempts', '<', self::MAX_ATTEMPTS);
            $row = (clone $q)->lockForUpdate()->first();
            if (! $row || $row->host !== $host) {
                return null;
            }

            $challenge = CourseAccessChallenge::fromRecord($row);

            // The request reference is shared with the instructor. A different browser
            // must not be able to spend the requesting browser's code retry budget.
            if (! $challenge->matchesRequestBrowser($secret)) {
                return null;
            }

            $entry = $challenge->redeem($space, $host, $secret, $code, $now);
            if (! $entry) {
                $q->increment('attempts');

                return null;
            }

            $grant = $entry['challenge'];
            if (! $this->eligible($grant) || $q->where('code_digest', $row->code_digest)->update($grant->record()) !== 1) {
                return null;
            }

            $this->audit($grant, 'redeemed', $now);

            return $entry['grant_secret'];
        });
    }

    public function allowsRead(int $space, string $host, string $ref, int $course, string $secret, int $now): bool
    {
        $row = $this->row($space, $host, $ref)->where('course_id', $course)
            ->where('grant_expires', '>', $now)->where('revoked', false)->first();
        if (! $row) {
            return false;
        }

        $grant = CourseAccessChallenge::fromRecord($row);

        return $grant->canRead($space, $host, $course, $secret, $now) && $this->eligible($grant);
    }

    public function revoke(int $space, string $host, string $ref, int $actor, int $now): bool
    {
        return DB::transaction(function () use ($space, $host, $ref, $actor, $now): bool {
            $q = $this->row($space, $host, $ref)->where('issuer_id', $actor)->where('revoked', false);
            $row = (clone $q)->lockForUpdate()->first();
            if (! $row || $row->host !== $host) {
                return false;
            }

            $grant = CourseAccessChallenge::fromRecord($row)->revoke();
            if ($q->update($grant->record()) !== 1) {
                return false;
            }

            $this->audit($grant, 'revoked', $now);

            return true;
        });
    }

    private function row(int $space, string $host, string $ref): Builder
    {
        $ref = preg_match('/\A[0-9a-f]{20}\z/D', $ref) ? $ref : '';

        return DB::table('temporary_course_access')->where('reference', $ref)
            ->where('environment_id', $space)->where('host', $host);
    }

    private function eligible(CourseAccessChallenge $grant): bool
    {
        return $grant->issuerId !== null && $grant->learnerId !== null
            && $grant->courseId !== null && $grant->enrollmentId !== null
            && $this->eligibility->allows($grant->spaceId, $grant->issuerId, $grant->learnerId, $grant->courseId, $grant->enrollmentId);
    }

    private function audit(CourseAccessChallenge $grant, string $action, int $now): void
    {
        DB::table('temporary_course_access_events')->insert([
            'reference' => $grant->reference,
            'environment_id' => $grant->spaceId,
            'instructor_id' => $grant->issuerId,
            'enrollment_id' => $grant->enrollmentId,
            'learner_id' => $grant->learnerId,
            'course_id' => $grant->courseId,
            'action' => $action,
            'occurred_at' => $now,
        ]);
    }
}
