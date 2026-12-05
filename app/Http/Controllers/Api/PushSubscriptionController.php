<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Support\Tenancy\EnvironmentResolver;
use App\Support\TrustedWebPushEndpoint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class PushSubscriptionController extends Controller
{
    public function vapidPublicKey(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => [
                'publicKey' => (string) config('services.vapid.public_key', ''),
            ],
        ]);
    }

    public function store(Request $request, int $environmentId): JsonResponse
    {
        $this->assertSpaceMembership($request, $environmentId);
        $userId = (int) Auth::id();

        $validator = Validator::make($request->all(), [
            'endpoint' => ['required', 'string', 'max:4096', function ($attribute, $value, $fail) {
                if (! is_string($value) || ! TrustedWebPushEndpoint::allows($value)) {
                    $fail('This browser push endpoint is not supported.');
                }
            }],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['required', 'string'],
            'keys.auth' => ['required', 'string'],
            'expirationTime' => ['nullable'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $endpoint = (string) $request->input('endpoint');
        $keys = (array) $request->input('keys');
        $endpointHash = hash('sha256', $endpoint);
        if (PushSubscription::where('endpoint_hash', $endpointHash)->where('user_id', '!=', $userId)->exists()) {
            return response()->json(['status' => 'error', 'code' => 'push_device_already_assigned'], 409);
        }

        $sub = PushSubscription::updateOrCreate(
            [
                'environment_id' => $environmentId,
                'user_id' => $userId,
                'endpoint_hash' => $endpointHash,
            ],
            [
                'endpoint' => $endpoint,
                'public_key' => (string) ($keys['p256dh'] ?? ''),
                'auth_token' => (string) ($keys['auth'] ?? ''),
                'content_encoding' => 'aes128gcm',
                'expiration_time' => null,
                'user_agent' => substr((string) $request->userAgent(), 0, 512),
            ]
        );

        return response()->json([
            'status' => 'success',
            'data' => [
                'id' => $sub->id,
            ],
        ]);
    }

    public function destroy(Request $request, int $environmentId): JsonResponse
    {
        $context = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE);
        abort_unless((int) $context?->environment?->id === $environmentId, 404);

        $userId = (int) Auth::id();

        $validator = Validator::make($request->all(), [
            'endpoint' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $endpoint = (string) $request->input('endpoint');

        PushSubscription::where('environment_id', $environmentId)
            ->where('user_id', $userId)
            ->where('endpoint', $endpoint)
            ->delete();

        return response()->json([
            'status' => 'success',
        ]);
    }

    private function assertSpaceMembership(Request $request, int $environmentId): void
    {
        $context = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE);
        $user = $request->user();
        abort_unless($user && (int) $context?->environment?->id === $environmentId
            && ($user->isStaffIn($environmentId) || $user->environments()->whereKey($environmentId)->exists()), 404);
    }
}
