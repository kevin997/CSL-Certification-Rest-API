<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAcademyStaff;
use App\Models\Environment;
use App\Models\PaymentGatewaySetting;
use App\Payments\Olkoo\LiveCheckout;
use App\Payments\Olkoo\MerchantConnectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OlkooPayLiveGatewayController extends Controller
{
    public function show(Request $request, LiveCheckout $checkout): JsonResponse
    {
        $space = (int) $request->attributes->get(EnsureAcademyStaff::ACADEMY_ID);
        $setting = $this->settings($space)->first();

        return response()->json(['data' => $this->view($checkout, $space, $setting)]);
    }

    public function update(Request $request, LiveCheckout $checkout): JsonResponse
    {
        $space = (int) $request->attributes->get(EnsureAcademyStaff::ACADEMY_ID);
        $input = $request->validate([
            'enabled' => ['required', 'boolean'], 'make_default' => ['sometimes', 'boolean'],
            'environment_id' => ['prohibited'], 'settings' => ['prohibited'], 'business_id' => ['prohibited'],
            'application_id' => ['prohibited'], 'webhook_url' => ['prohibited'],
        ]);
        $on = (bool) $input['enabled'];
        if ($on && ! $checkout->configured($space)) {
            return response()->json(['message' => 'The approved Olkoo Pay connection is not available for this space.'], 409);
        }

        $setting = DB::transaction(function () use ($space, $input, $on): ?PaymentGatewaySetting {
            Environment::withoutGlobalScopes()->whereKey($space)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
            $setting = $this->settings($space)->first();
            if ($setting === null && ! $on) {
                return null;
            }
            $setting ??= new PaymentGatewaySetting([
                'environment_id' => $space, 'gateway_name' => LiveCheckout::CODE, 'code' => LiveCheckout::CODE,
                'display_name' => 'Olkoo Pay', 'mode' => 'live', 'settings' => [],
                'is_default' => false,
            ]);
            $setting->status = $on;
            if ($on && ($input['make_default'] ?? false)) {
                // Never change another space or its shared platform defaults.
                DB::table('payment_gateway_settings')->where('environment_id', $space)
                    ->where('is_default', true)->where('code', '!=', LiveCheckout::CODE)->update(['is_default' => false]);
                $setting->is_default = true;
            } elseif (! $on) {
                $setting->is_default = false;
            }
            $setting->save();

            return $setting;
        }, 3);

        return response()->json(['data' => $this->view($checkout, $space, $setting)]);
    }

    public function beginConnection(Request $request, MerchantConnectionService $connection): JsonResponse
    {
        $space = Environment::withoutGlobalScopes()->findOrFail((int) $request->attributes->get(EnsureAcademyStaff::ACADEMY_ID));
        $url = $connection->begin($space, (string) $request->user()->getAuthIdentifier());

        return $url === null ? response()->json(['message' => 'Olkoo merchant connection is unavailable.'], 409)
            : response()->json(['data' => ['authorization_url' => $url]]);
    }

    public function finishConnection(Request $request, MerchantConnectionService $connection): JsonResponse
    {
        $payload = $request->validate(['state' => ['required', 'uuid'], 'code' => ['required', 'string', 'size:43']]);
        $space = (int) $request->attributes->get(EnsureAcademyStaff::ACADEMY_ID);
        $result = $connection->exchange($space, (string) $request->user()->getAuthIdentifier(), $payload['state'], $payload['code']);

        return $result ? response()->json(['data' => ['connected' => true]])
            : response()->json(['message' => 'This Olkoo merchant connection could not be completed.'], 409);
    }

    private function settings(int $space)
    {
        return PaymentGatewaySetting::withoutGlobalScopes()->where('environment_id', $space)->where('code', LiveCheckout::CODE);
    }

    private function view(LiveCheckout $checkout, int $space, ?PaymentGatewaySetting $setting): array
    {
        $connection = app(MerchantConnectionService::class);

        return [
            'can_connect' => $connection->enabled(),
            'connected' => $connection->connection($space) !== null || $checkout->configured($space),
            'available' => $checkout->configured($space),
            'enabled' => (bool) $setting?->status,
            'is_default' => (bool) $setting?->is_default,
        ];
    }
}
