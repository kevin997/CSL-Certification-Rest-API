<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PaymentGateways\PaystackNigeriaCheckout;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaystackNigeriaController extends Controller
{
    public function __construct(private readonly PaystackNigeriaCheckout $checkout) {}

    public function start(Request $request, int $transaction): JsonResponse
    {
        $this->requireSandbox();
        $tenant = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE)?->environment;
        abort_unless($tenant?->isDomainLive() && $request->user(), 404);
        $result = $this->checkout->start((int) $tenant->id, (int) $request->user()->id, $transaction);

        return response()->json(['data'=>$result], $result['status'] === 'reconcile' ? 202 : 200)
            ->header('Cache-Control', 'private, no-store');
    }

    public function webhook(Request $request, int $environment): JsonResponse
    {
        $this->requireSandbox();
        try {
            $result = $this->checkout->acceptSignedWebhook(
                $environment, $request->getContent(), $request->headers->get('Paystack-Signature', ''),
            );
        } catch (ConnectionException) {
            $result = 'unverified';
        }

        // No success acknowledgment before the trusted verifier settles or confirms a duplicate.
        return response()->json(['status'=>$result], in_array($result, ['unverified', 'failed'], true) ? 503 : 200)
            ->header('Cache-Control', 'no-store');
    }

    private function requireSandbox(): void
    {
        abort_unless(config('paystack-checkout.sandbox') && app()->environment('testing', 'local', 'staging'), 404);
    }
}
