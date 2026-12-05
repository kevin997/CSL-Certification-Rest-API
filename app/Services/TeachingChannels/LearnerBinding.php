<?php

namespace App\Services\TeachingChannels;

use DateTimeImmutable;
use PDO;
use RuntimeException;

/** An atomic binding claim. Callers must supply server-verified scope and channel proof. */
final class LearnerBinding
{
    public function __construct(private readonly PDO $database) {}

    public function issue(int $tenant, int $connection, int $learner, DateTimeImmutable $now): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $statement = $this->database->prepare('INSERT INTO teaching_binding_claims
            (token_hash, tenant_id, connection_id, learner_id, expires_at) VALUES (?, ?, ?, ?, ?)');
        if (! $statement->execute([hash('sha256', $token), $tenant, $connection, $learner, $now->getTimestamp() + 600])) {
            throw new RuntimeException('Unable to issue teaching channel claim.');
        }

        return $token;
    }

    /**
     * The learner must be signed in and expressly opt in after proving inbox control.
     * The adapter, not the learner, verifies the peer and the caller encrypts it with the application key.
     */
    public function consume(string $token, int $tenant, int $connection, int $learner, string $encryptedVerifiedPeer, bool $optIn, DateTimeImmutable $now): bool
    {
        if (! $optIn || ! preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) || $encryptedVerifiedPeer === '' || strlen($encryptedVerifiedPeer) > 2048) {
            return false;
        }

        // Conditional update is a single atomic claim. Zero rows covers expiry, wrong scope and replay.
        $statement = $this->database->prepare('UPDATE teaching_binding_claims
            SET consumed_at = ?, encrypted_peer = ? WHERE token_hash = ? AND tenant_id = ?
            AND connection_id = ? AND learner_id = ? AND expires_at > ? AND consumed_at IS NULL');
        $timestamp = $now->getTimestamp();
        if (! $statement->execute([$timestamp, $encryptedVerifiedPeer, hash('sha256', $token), $tenant, $connection, $learner, $timestamp])) {
            throw new RuntimeException('Unable to consume teaching channel claim.');
        }

        return $statement->rowCount() === 1;
    }
}
