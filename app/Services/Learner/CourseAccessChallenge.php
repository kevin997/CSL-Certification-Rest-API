<?php

declare(strict_types=1);

namespace App\Services\Learner;

/**
 * Value object for a pending, browser-bound, read-only course access request.
 * It does not authenticate a user. Callers must store transitions atomically,
 * audit without secrets, and reauthorize the exact grant on approval, redeem,
 * and each read. Do not plug this into a standard authentication guard.
 */
final readonly class CourseAccessChallenge
{
    private const REQUEST_TTL = 600;
    private const APPROVAL_TTL = 300;
    private const GRANT_TTL = 1800;

    public function __construct(
        public string $reference,
        public int $spaceId,
        public string $host,
        private string $browserDigest,
        private int $requestExpires,
        public ?int $issuerId = null,
        public ?int $enrollmentId = null,
        public ?int $learnerId = null,
        public ?int $courseId = null,
        private ?string $codeDigest = null,
        private ?int $approvalExpires = null,
        private ?int $grantExpires = null,
        private bool $revoked = false,
    ) {}

    /** @return array{challenge: self, browser_secret: string} */
    public static function start(int $spaceId, string $host, int $now): array
    {
        if ($spaceId < 1 || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || $host !== strtolower($host) || ! str_contains($host, '.') || str_ends_with($host, '.')) {
            throw new \InvalidArgumentException('Canonical training space required');
        }

        $secret = bin2hex(random_bytes(32));

        return [
            'challenge' => new self(bin2hex(random_bytes(10)), $spaceId, $host, self::digest('browser', $secret), $now + self::REQUEST_TTL),
            'browser_secret' => $secret,
        ];
    }

    /** @return array{challenge: self, approval_code: string}|null */
    public function approve(
        int $spaceId, string $host, int $issuerId, int $enrollmentId, int $learnerId, int $courseId, int $now
    ): ?array {
        if (! $this->onOrigin($spaceId, $host) || $this->revoked || $this->issuerId !== null
            || $now >= $this->requestExpires || min($issuerId, $enrollmentId, $learnerId, $courseId) < 1 || $issuerId === $learnerId) {
            return null;
        }

        $code = strtoupper(bin2hex(random_bytes(10)));

        return [
            'challenge' => new self(
                $this->reference, $this->spaceId, $this->host, $this->browserDigest, $this->requestExpires,
                $issuerId, $enrollmentId, $learnerId, $courseId, self::digest('approval', $code),
                min($now + self::APPROVAL_TTL, $this->requestExpires),
            ),
            'approval_code' => $code,
        ];
    }

    /** @return array{challenge: self, grant_secret: string}|null */
    public function redeem(int $spaceId, string $host, string $browserSecret, string $code, int $now): ?array
    {
        // Do not trim broadly or accept unbounded strings before hashing.
        if (! $this->onOrigin($spaceId, $host) || $this->revoked
            || $this->grantExpires !== null || $this->approvalExpires === null
            || $this->codeDigest === null || $now >= $this->approvalExpires
            || ! $this->matchesRequestBrowser($browserSecret)
            || ! preg_match('/\A[0-9A-F]{20}\z/D', $code)
            || ! hash_equals($this->codeDigest, self::digest('approval', $code))) {
            return null;
        }

        $secret = bin2hex(random_bytes(32));

        return [
            'challenge' => new self(
                $this->reference, $this->spaceId, $this->host, self::digest('grant', $secret), $this->requestExpires,
                $this->issuerId, $this->enrollmentId, $this->learnerId, $this->courseId,
                null, null, $now + self::GRANT_TTL,
            ),
            'grant_secret' => $secret,
        ];
    }

    public function matchesRequestBrowser(string $secret): bool
    {
        return ! $this->revoked && $this->grantExpires === null
            && (bool) preg_match('/\A[0-9a-f]{64}\z/D', $secret)
            && hash_equals($this->browserDigest, self::digest('browser', $secret));
    }

    public function canRead(
        int $spaceId, string $host, int $courseId, string $browserSecret, int $now,
    ): bool {
        return ! $this->revoked && $this->onOrigin($spaceId, $host) && $this->courseId === $courseId
            && $this->grantExpires !== null && $now < $this->grantExpires
            && (bool) preg_match('/\A[0-9a-f]{64}\z/D', $browserSecret)
            && hash_equals($this->browserDigest, self::digest('grant', $browserSecret));
    }

    public function revoke(): self
    {
        return new self(
            $this->reference, $this->spaceId, $this->host, $this->browserDigest, $this->requestExpires,
            $this->issuerId, $this->enrollmentId, $this->learnerId, $this->courseId, null, null, null, true,
        );
    }

    /** Persistence only. Do not serialize this record into an HTTP response. */
    public function record(): array
    {
        return [
            'reference' => $this->reference,
            'environment_id' => $this->spaceId,
            'host' => $this->host,
            'browser_digest' => $this->browserDigest,
            'request_expires' => $this->requestExpires,
            'issuer_id' => $this->issuerId,
            'enrollment_id' => $this->enrollmentId,
            'learner_id' => $this->learnerId,
            'course_id' => $this->courseId,
            'code_digest' => $this->codeDigest,
            'approval_expires' => $this->approvalExpires,
            'grant_expires' => $this->grantExpires,
            'revoked' => $this->revoked,
        ];
    }

    public static function fromRecord(object $row): self
    {
        $int = static fn ($v): ?int => $v === null ? null : (int) $v;

        return new self(
            $row->reference, (int) $row->environment_id, $row->host, $row->browser_digest, (int) $row->request_expires,
            $int($row->issuer_id), $int($row->enrollment_id), $int($row->learner_id), $int($row->course_id),
            $row->code_digest, $int($row->approval_expires), $int($row->grant_expires), (bool) $row->revoked,
        );
    }

    private function onOrigin(int $spaceId, string $host): bool
    {
        return $spaceId === $this->spaceId && $host === $this->host;
    }

    private static function digest(string $kind, string $secret): string
    {
        return hash('sha256', "kursa-course-access-v1\0".$kind."\0".$secret);
    }
}
