<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Http\Controllers\Controller;
use App\Models\WithdrawalRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WithdrawalController extends Controller
{
    /**
     * List instructor's withdrawal requests
     */
    public function index(Request $request): JsonResponse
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

        $query = WithdrawalRequest::where('environment_id', $environment->id)
            ->with('commissions');

        // Filter by status
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        // Sort by created_at descending
        $query->orderBy('created_at', 'desc');

        $withdrawals = $query->paginate($request->get('per_page', 15));

        return response()->json([
            'success' => true,
            'data' => $withdrawals,
        ]);
    }

    /**
     * Create new withdrawal request
     */
    public function store(Request $request): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Your payment provider handles payouts. Manage payouts in your provider account.',
        ], 410);
    }

    /**
     * Get withdrawal request details
     */
    public function show(Request $request, int $id): JsonResponse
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

        $withdrawal = WithdrawalRequest::where('id', $id)
            ->where('environment_id', $environment->id)
            ->with('commissions.transaction')
            ->first();

        if (! $withdrawal) {
            return response()->json([
                'success' => false,
                'message' => 'Withdrawal request not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $withdrawal,
        ]);
    }
}
