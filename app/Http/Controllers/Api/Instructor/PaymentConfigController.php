<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentConfigController extends Controller
{
    /**
     * Get current payment configuration
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        // Get instructor's environment
        $environment = $user->ownedEnvironments()->first();

        if (! $environment) {
            return response()->json([
                'success' => false,
                'message' => 'No environment found for this instructor',
            ], 404);
        }

        // Get payment settings from environment metadata or settings column
        // For now, we'll use a settings JSON column (you may need to add this via migration)
        $paymentSettings = $environment->payment_settings ?? [
            'withdrawal_method' => null,
            'withdrawal_details' => [],
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'withdrawal_method' => $paymentSettings['withdrawal_method'] ?? null,
                'withdrawal_details' => $paymentSettings['withdrawal_details'] ?? [],
                'available_methods' => [
                    'bank_transfer' => [
                        'name' => 'Bank Transfer',
                        'fields' => [
                            'account_name' => 'Account Holder Name',
                            'account_number' => 'Account Number',
                            'bank_name' => 'Bank Name',
                            'bank_code' => 'Bank Code (Optional)',
                            'swift_code' => 'SWIFT Code (Optional)',
                        ],
                    ],
                    'paypal' => [
                        'name' => 'PayPal',
                        'fields' => [
                            'paypal_email' => 'PayPal Email Address',
                        ],
                    ],
                    'mobile_money' => [
                        'name' => 'Mobile Money',
                        'fields' => [
                            'phone_number' => 'Phone Number',
                            'provider' => 'Provider (orange_money or mtn_mobile_money)',
                            'account_name' => 'Account Name',
                        ],
                    ],
                ],
            ],
        ]);
    }

    /**
     * Update withdrawal method and details
     */
    public function update(Request $request): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Your payment provider manages payout destinations and payouts. Configure them in your provider account.',
        ], 410);
    }

    /**
     * Get centralized payment gateway configuration
     */
    public function getCentralizedConfig(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'use_centralized_gateways' => false,
                'centralized_gateways_available' => false,
            ],
        ]);
    }

    /** Spaces connect their own payment provider accounts. */
    public function toggleCentralized(Request $request): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Connect your own payment provider account to accept payments for your space.',
        ], 410);
    }
}
