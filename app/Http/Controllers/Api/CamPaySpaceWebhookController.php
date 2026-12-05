<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Services\PaymentGateways\CamPayHostedAttempt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class CamPaySpaceWebhookController extends Controller
{
    public function __invoke(Request $request, int $spaceId, CamPayHostedAttempt $attempt): JsonResponse
    {
        $fields = $request->validate(['external_reference' => ['required', 'string', 'max:90'], 'reference' => ['required', 'uuid'], 'signature' => ['required', 'string', 'max:4096']]);
        $id = Transaction::withoutGlobalScopes()->whereNull('deleted_at')->where('payment_method', 'campay')->where('environment_id', $spaceId)->where('transaction_id', $fields['external_reference'])->value('id');
        abort_unless($id, 404);
        try {
            $result = $attempt->reconcile($spaceId, $id, $fields['reference'], $fields['signature']);

            return response()->json(['status' => $result], in_array($result, ['pending', 'unverified'], true) ? 202 : ($result === 'failed' ? 503 : 200));
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\RuntimeException|ConnectionException $e) {
            return response()->json(['status' => 'verification_unavailable'], 503);
        }
    }
}
