<?php

namespace App\Services\TeachingChannels;

use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/** Internal persistence only. Callers derive actor, tenant and course permissions from authenticated membership. */
final class SpaceChannelStore
{
    public function __construct(private readonly Connection $db) {}

    public function create(int $space, string $channel, ?string $providerReference = null): int
    {
        if (! in_array($channel, ['telegram', 'whatsapp'], true)) {
            throw new InvalidArgumentException('Unsupported teaching channel.');
        }

        return $this->db->table('teaching_connections')->insertGetId([
            'tenant_id' => $space, 'channel' => $channel,
            'encrypted_provider_ref' => $providerReference === null ? null : encrypt($providerReference),
        ]);
    }

    /** Reserve the stable identity from a trusted getMe response before changing the bot's webhook. */
    public function claimTelegramBot(int $space, int $connection, string $verifiedBotId): bool
    {
        if (! preg_match('/^[1-9][0-9]{0,19}$/D', $verifiedBotId)) {
            return false;
        }

        try {
            return $this->db->transaction(function () use ($space, $connection, $verifiedBotId) {
                $query = $this->connection($space, $connection)->where('channel', 'telegram');
                $record = (clone $query)->lockForUpdate()->first();
                if (! $record) {
                    return false;
                }
                if ($record->telegram_bot_id !== null) {
                    return $record->telegram_bot_id === $verifiedBotId;
                }

                return $query->whereNull('telegram_bot_id')->update(['telegram_bot_id' => $verifiedBotId]) === 1;
            });
        } catch (UniqueConstraintViolationException) {
            // Another space owns this bot. Do not register or change a provider webhook.
            return false;
        }
    }

    public function optIn(int $space, int $connection, int $learner, string $claim, int $now): bool
    {
        return $this->db->transaction(function () use ($space, $connection, $learner, $claim, $now) {
            if (! $this->connection($space, $connection)->lockForUpdate()->first()) {
                return false;
            }
            $scope = ['tenant_id' => $space, 'connection_id' => $connection, 'learner_id' => $learner];
            $query = $this->db->table('teaching_binding_claims')->where($scope)->where('token_hash', hash('sha256', $claim));
            $proof = (clone $query)->whereNotNull('consumed_at')->whereNotNull('encrypted_peer')->where('expires_at', '>', $now)->lockForUpdate()->first();
            if (! $proof) {
                return false;
            }
            $this->db->table('teaching_subscriptions')->updateOrInsert($scope, ['encrypted_peer' => $proof->encrypted_peer, 'opted_in_at' => $now]);
            $this->db->table('teaching_binding_claims')->where($scope)->delete();

            return true;
        });
    }

    public function optOut(int $space, int $connection, int $learner): void
    {
        $this->db->transaction(function () use ($space, $connection, $learner) {
            if (! $this->connection($space, $connection)->lockForUpdate()->first()) {
                return;
            }
            $scope = ['tenant_id' => $space, 'connection_id' => $connection, 'learner_id' => $learner];
            $this->db->table('teaching_binding_claims')->where($scope)->delete();
            $this->db->table('teaching_subscriptions')->where($scope)->delete();
        });
    }

    public function disconnect(int $space, int $connection): bool
    {
        return $this->connection($space, $connection)->delete() === 1;
    }

    private function connection(int $space, int $connection): \Illuminate\Database\Query\Builder
    {
        return $this->db->table('teaching_connections')->where('tenant_id', $space)->where('id', $connection);
    }
}
