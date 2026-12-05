<?php

use App\Services\TeachingChannels\LearnerBinding;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../app/Services/TeachingChannels/LearnerBinding.php';

final class TeachingLearnerBindingTest extends TestCase
{
    public function test_scope_consent_expiry_and_replay(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE teaching_binding_claims (token_hash TEXT PRIMARY KEY,
            tenant_id INT, connection_id INT, learner_id INT, expires_at INT,
            consumed_at INT, encrypted_peer TEXT)');
        $service = new LearnerBinding($db);
        $now = new DateTimeImmutable('2026-12-05T12:00:00Z');
        $token = $service->issue(1, 2, 3, $now);
        $this->assertNotSame($token, $db->query('SELECT token_hash FROM teaching_binding_claims')->fetchColumn());
        $this->assertFalse($service->consume($token, 5, 2, 3, 'fixture-ciphertext', true, $now));
        $this->assertFalse($service->consume($token, 1, 6, 3, 'fixture-ciphertext', true, $now));
        $this->assertFalse($service->consume($token, 1, 2, 7, 'fixture-ciphertext', true, $now));
        $this->assertFalse($service->consume($token, 1, 2, 3, 'fixture-ciphertext', false, $now));
        $this->assertFalse($service->consume($token, 1, 2, 3, 'fixture-ciphertext', true, $now->modify('+10 minutes')));
        $this->assertTrue($service->consume($token, 1, 2, 3, 'fixture-ciphertext', true, $now->modify('+599 seconds')));
        $this->assertFalse($service->consume($token, 1, 2, 3, 'different-ciphertext', true, $now->modify('+599 seconds')));
        $this->assertSame('fixture-ciphertext', $db->query('SELECT encrypted_peer FROM teaching_binding_claims')->fetchColumn());
        $otherSpaceToken = $service->issue(5, 6, 3, $now);
        $this->assertFalse($service->consume($otherSpaceToken, 1, 2, 3, 'fixture-ciphertext', true, $now));
        $this->assertTrue($service->consume($otherSpaceToken, 5, 6, 3, 'other-ciphertext', true, $now));
    }
}
