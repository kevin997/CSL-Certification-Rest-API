<?php

namespace App\Services;

use App\Models\PaymentGatewaySetting;
use App\Models\TaraPayout;
use App\Models\TaraPayoutDestination;
use App\Scopes\EnvironmentScope;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TaraPayoutService
{
    public function submit(TaraPayoutDestination $destination, int $amount, string $requestId, int $operatorId): TaraPayout
    {
        $payout = TaraPayout::firstOrCreate(['request_id' => $requestId], [
            'destination_id' => $destination->id,
            'amount' => $amount,
            'created_by' => $operatorId,
            'status' => 'pending',
        ]);

        if ($payout->destination_id !== $destination->id || $payout->amount !== $amount || $payout->created_by !== $operatorId) {
            throw new ConflictHttpException('This request ID has already been used for another payout.');
        }

        if (! $payout->wasRecentlyCreated) {
            return $payout;
        }

        $gateway = PaymentGatewaySetting::withoutGlobalScope(EnvironmentScope::class)
            ->where('environment_id', 15)
            ->where('code', 'taramoney')
            ->where('status', true)
            ->where('mode', 'live')
            ->first();
        $apiKey = $gateway?->getSetting('api_key');
        $businessId = $gateway?->getSetting('business_id');

        if (! is_string($apiKey) || trim($apiKey) === '' || ! is_string($businessId) || trim($businessId) === '') {
            $payout->update(['status' => 'unavailable']);

            return $payout;
        }

        $payload = ['apiKey' => $apiKey, 'businessId' => $businessId, 'amount' => $amount];
        $endpoint = '/mobilemoneypayout';
        if ($destination->type === 'mobile_money') {
            $payload['phoneNumber'] = $destination->identifier;
        } else {
            $endpoint = '/payout/create';
            $payload += [
                'receiverName' => $destination->name,
                'receiverPhoneNumber' => $destination->phone_number,
                'receiverId' => $destination->identifier,
                'paymentMethod' => [
                    'paypal' => 'PAYPAL',
                    'bank' => 'BANK_WIRE_TRANSFER',
                    'tara_business' => 'TARA_BUSINESS',
                ][$destination->type],
            ];
        }

        try {
            $response = Http::acceptJson()->asJson()->withToken($apiKey)
                ->withoutRedirecting()->connectTimeout(5)->timeout(45)
                ->post('https://www.dklo.co/api/tara'.$endpoint, $payload);
            $providerStatus = strtoupper((string) $response->json('status', ''));
            $status = 'uncertain';
            if (($response->successful() && $providerStatus === 'FAILURE') || in_array($response->status(), [400, 401, 403, 404, 405, 415, 422, 429], true)) {
                $status = 'failed';
            } elseif ($response->successful() && in_array($providerStatus, ['SUCCESS', 'PAID'], true)) {
                $status = 'submitted';
            } elseif ($response->successful() && $providerStatus === 'PENDING') {
                $status = 'pending';
            }
            $reference = $response->json('payoutId');
            $reference = is_string($reference) ? mb_substr($reference, 0, 191) : null;
        } catch (\Throwable) {
            $status = 'uncertain';
            $reference = null;
        }

        $payout->update(['status' => $status, 'reference' => $reference]);

        return $payout;
    }
}
