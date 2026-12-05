<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\TaraPayoutDestination;
use App\Services\TaraPayoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaraPayoutController extends Controller
{
    public function destinations(Request $request): JsonResponse
    {
        abort_unless($request->user()?->role === UserRole::SUPER_ADMIN, 403);

        return response()->json(['data' => TaraPayoutDestination::orderByDesc('id')->get()
            ->map(fn (TaraPayoutDestination $destination): array => $destination->destinationData())]);
    }

    public function storeDestination(Request $request): JsonResponse
    {
        abort_unless($request->user()?->role === UserRole::SUPER_ADMIN, 403);
        abort_unless($request->isJson(), 415, 'Send the request as application/json.');

        $identifier = $request->input('identifier');
        $phoneNumber = $request->input('phoneNumber');
        if (is_string($identifier) && $request->input('type') === 'bank') {
            $identifier = strtoupper(preg_replace('/\s+/', '', $identifier));
        }
        if (is_string($identifier) && $request->input('type') === 'mobile_money') {
            $identifier = preg_replace('/[\s+]/', '', $identifier);
            $phoneNumber = $identifier;
        }
        if (is_string($phoneNumber)) {
            $phoneNumber = preg_replace('/[\s+]/', '', $phoneNumber);
        }
        $request->merge(['identifier' => $identifier, 'phoneNumber' => $phoneNumber]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(['mobile_money', 'paypal', 'bank', 'tara_business'])],
            'identifier' => [
                'required', 'string', 'max:254',
                Rule::when($request->input('type') === 'mobile_money', ['regex:/^2376[0-9]{8}$/']),
                Rule::when($request->input('type') === 'paypal', ['email:rfc']),
                Rule::when($request->input('type') === 'bank', [function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! $this->validIban($value)) {
                        $fail('Enter a valid bank IBAN.');
                    }
                }]),
            ],
            'phoneNumber' => ['required', 'string', 'regex:/^2376[0-9]{8}$/'],
        ]);
        $destination = TaraPayoutDestination::create([
            'name' => $validated['name'],
            'type' => $validated['type'],
            'identifier' => $validated['identifier'],
            'phone_number' => $validated['phoneNumber'],
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['data' => $destination->destinationData()], 201);
    }

    public function store(Request $request, TaraPayoutService $service): JsonResponse
    {
        abort_unless($request->user()?->role === UserRole::SUPER_ADMIN, 403);
        abort_unless($request->isJson(), 415, 'Send the request as application/json.');

        if (! config('tara-payouts.execution_enabled')) {
            return response()->json([
                'data' => ['status' => 'unavailable', 'reference' => null],
                'message' => 'Tara payout execution is not enabled.',
            ], 503);
        }

        $validated = $request->validate([
            'destinationId' => ['required', 'integer', 'exists:tara_payout_destinations,id'],
            'amount' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'requestId' => ['required', 'uuid'],
        ]);
        $payout = $service->submit(
            TaraPayoutDestination::findOrFail($validated['destinationId']),
            (int) $validated['amount'],
            strtolower($validated['requestId']),
            $request->user()->id,
        );
        $messages = [
            'submitted' => 'Tara has accepted the payout request.',
            'pending' => 'The payout is pending. Keep the request reference and check TaraMoney for confirmation.',
            'failed' => 'Tara rejected the payout. Verify the destination and Tara payout access.',
            'unavailable' => 'The Bootcamps Tara payout credentials are unavailable.',
            'uncertain' => 'The payout outcome is uncertain. Check Tara before starting another payout.',
        ];
        $httpStatus = match ($payout->status) {
            'failed' => 422,
            'unavailable' => 503,
            default => 200,
        };

        return response()->json([
            'data' => ['status' => $payout->status, 'reference' => $payout->reference],
            'message' => $messages[$payout->status],
        ], $httpStatus);
    }

    private function validIban(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $value)) {
            return false;
        }
        $rearranged = substr($value, 4).substr($value, 0, 4);
        $remainder = 0;
        foreach (str_split($rearranged) as $character) {
            $digits = ctype_alpha($character) ? (string) (ord($character) - 55) : $character;
            $remainder = (int) ($remainder.$digits) % 97;
        }

        return $remainder === 1;
    }
}
