<?php

namespace App\Support\Tenancy;

use DateTimeImmutable;

interface DomainClaimProofWriter
{
    /**
     * Atomically record evidence only for this exact pending, unexpired,
     * server-owned generation. A false result means the caller must reload
     * state (rotation, cancellation, expiry, or loss of ownership).
     * Do not publish or modify public domain projections here.
     */
    public function recordIfCurrent(
        int $claimId,
        int $generation,
        int $environmentId,
        string $hostname,
        string $nonceHash,
        DateTimeImmutable $expiresAt,
        DateTimeImmutable $observedAt,
    ): bool;
}
