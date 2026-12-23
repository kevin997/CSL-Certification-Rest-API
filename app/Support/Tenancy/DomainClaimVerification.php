<?php

namespace App\Support\Tenancy;

use Closure;
use DateTimeImmutable;

final readonly class DomainClaimVerification
{
    /** @param Closure(): DateTimeImmutable $clock */
    public function __construct(
        private DomainOwnershipDns $dns,
        private DomainClaimProofWriter $proofs,
        private Closure $clock,
    ) {}

    /**
     * The caller supplies a server-loaded challenge and an already-authorized
     * environment. This layer intentionally does not attach or promote domains.
     */
    public function verify(
        int $claimId,
        int $generation,
        DomainClaimChallenge $challenge,
        int $authorizedEnvironmentId,
        string $canonicalHostname,
    ): bool {
        if ($claimId < 1 || $generation < 1) {
            return false;
        }

        $beganAt = ($this->clock)();

        if (! $challenge->provedBy($this->dns, $authorizedEnvironmentId, $canonicalHostname, $beganAt)) {
            return false;
        }

        // DNS work occurs outside database locks. Re-evaluate freshness after
        // it returns, then let the store match the original generation.
        $observedAt = ($this->clock)();
        if ($observedAt < $beganAt || $observedAt >= $challenge->expiresAt) {
            return false;
        }

        return $this->proofs->recordIfCurrent(
            $claimId,
            $generation,
            $authorizedEnvironmentId,
            $canonicalHostname,
            hash('sha256', $challenge->nonce),
            $challenge->expiresAt,
            $observedAt,
        );
    }
}
