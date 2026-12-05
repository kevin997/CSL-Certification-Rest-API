<?php

namespace App\Services\TeachingChannels;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;

final class TeachingBindingWorkflow
{
    public function __construct(private readonly Connection $db, private readonly Encrypter $encrypter) {}

    /** The route must resolve the connection and its credentials server-side (never from the event body). */
    public function telegram(int $space, int $connection, string $secret, ?string $header, string $raw, int $now): bool
    {
        $proof = TelegramWebhookProof::verify($space, $connection, $secret, $header, $raw);

        return $proof !== null && $this->stage($space, $connection, 'telegram', $proof, $now);
    }

    public function whatsapp(int $space, int $connection, string $session, string $secret, ?string $algorithm, ?string $signature, string $raw, int $now): bool
    {
        $proof = WahaWebhookProof::verify($space, $connection, $session, $secret, $algorithm, $signature, $raw);

        return $proof !== null && $this->stage($space, $connection, 'whatsapp', $proof, $now);
    }

    /** A valid incoming proof stages a candidate only. A signed-in learner must still opt in separately. */
    private function stage(int $space, int $connection, string $channel, array $proof, int $now): bool
    {
        return $this->db->transaction(function () use ($space, $connection, $channel, $proof, $now) {
            $bound = $this->db->table('teaching_connections')->where('tenant_id', $space)->where('id', $connection)
                ->where('channel', $channel)->lockForUpdate()->first();
            if (! $bound) {
                return false;
            }

            return $this->db->table('teaching_binding_claims')
                ->where('tenant_id', $space)->where('connection_id', $connection)
                ->where('token_hash', hash('sha256', $proof['claim']))->where('expires_at', '>', $now)
                ->whereNull('consumed_at')->update([
                    'consumed_at' => $now,
                    'encrypted_peer' => $this->encrypter->encrypt($proof['peer']),
                ]) === 1;
        });
    }
}
