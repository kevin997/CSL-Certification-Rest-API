<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\User;
use App\Support\TrustedWebPushEndpoint;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Illuminate\Support\Facades\Log;

class PushNotificationService
{
    private function buildWebPush(): ?WebPush
    {
        $publicKey = (string) config('services.vapid.public_key', '');
        $privateKey = (string) config('services.vapid.private_key', '');
        $subject = (string) config('services.vapid.subject', '');

        if ($publicKey === '' || $privateKey === '') {
            return null;
        }

        return new WebPush([
            'VAPID' => [
                'subject' => $subject,
                'publicKey' => $publicKey,
                'privateKey' => $privateKey,
            ],
        ], [], 10, ['allow_redirects' => false, 'connect_timeout' => 4]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function sendToUser(int $environmentId, int $userId, array $payload): void
    {
        $user = User::find($userId);
        if (! $user || (! $user->isStaffIn($environmentId) && ! $user->environments()->whereKey($environmentId)->exists())) {
            return;
        }
        $webPush = $this->buildWebPush();
        if (!$webPush) {
            return;
        }

        $subs = PushSubscription::where('environment_id', $environmentId)
            ->where('user_id', $userId)
            ->get();

        if ($subs->isEmpty()) {
            return;
        }

        $json = json_encode($payload);
        if ($json === false) {
            return;
        }

        foreach ($subs as $sub) {
            // Older or concurrent registrations may share a browser endpoint.
            // Treat conflicting accounts as ambiguous rather than sending either account's notifications.
            if (! TrustedWebPushEndpoint::allows($sub->endpoint)
                || PushSubscription::where('endpoint_hash', $sub->endpoint_hash)->where('user_id', '!=', $userId)->exists()) {
                continue;
            }

            try {
                $subscription = Subscription::create([
                    'endpoint' => $sub->endpoint,
                    'publicKey' => $sub->public_key,
                    'authToken' => $sub->auth_token,
                    'contentEncoding' => $sub->content_encoding,
                ]);

                $webPush->queueNotification($subscription, $json);
            } catch (\Throwable $e) {
                Log::warning('Failed to queue web push notification', [
                    'environment_id' => $environmentId,
                    'user_id' => $userId,
                    'error_type' => get_class($e),
                ]);
            }
        }

        try {
            foreach ($webPush->flush() as $report) {
                if (! $report->isSuccess() && $report->isSubscriptionExpired()) {
                    $endpoint = $report->getRequest()->getUri()->__toString();

                    PushSubscription::where('environment_id', $environmentId)
                        ->where('user_id', $userId)
                        ->where('endpoint', $endpoint)
                        ->delete();
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to flush web push notifications', [
                'environment_id' => $environmentId,
                'user_id' => $userId,
                'error_type' => get_class($e),
            ]);
        }
    }
}
