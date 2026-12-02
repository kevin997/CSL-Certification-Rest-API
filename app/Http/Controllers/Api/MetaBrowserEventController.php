<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Services\MetaConversionsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MetaBrowserEventController extends Controller
{
    public function config(Request $request, MetaConversionsService $meta): JsonResponse
    {
        $origin = $request->header('Origin');
        $config = ['pixel_ids' => $meta->browserPixels($origin)];
        if ($origin === 'https://bootcamps.csl-brands.com' && $meta->bootcampsPartnerPixel() !== null) {
            $space = Environment::withoutGlobalScopes()->find(config('services.meta_conversions.bootcamps_partner_environment_id', 15));
            if ($space && $meta->offersBootcampsPartnerMeasurement($space, $origin)) {
                $config['partner_consent_version'] = MetaConversionsService::BOOTCAMPS_PARTNER_CONSENT_VERSION;
            }
        }
        return response()->json($config)
            ->header('Cache-Control', 'private, no-store')->header('Vary', 'Origin');
    }

    public function __invoke(Request $request, MetaConversionsService $meta): JsonResponse
    {
        $origin = $request->header('Origin');
        if ($request->input('ads_measurement_consent') !== true || $meta->browserPixels($origin) === []) {
            abort(403);
        }

        $validator = Validator::make($request->all(), [
            'event_name' => ['required', Rule::in(['PageView', 'ViewContent', 'AddToCart', 'InitiateCheckout', 'AddPaymentInfo', 'AccessCodeStart'])],
            'event_id' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z0-9:._-]+$/'],
            'event_source_url' => ['required', 'url', 'max:2048'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'currency' => ['nullable', 'regex:/^[A-Z]{3}$/'],
            'content_name' => ['nullable', 'string', 'max:200'],
            'content_type' => ['nullable', 'string', 'max:50'],
            'content_ids' => ['nullable', 'array', 'max:20'],
            'content_ids.*' => ['string', 'max:100'],
        ]);

        if ($validator->fails()) {
            Log::warning('Rejected meta browser event validation');

            throw new ValidationException($validator);
        }

        $data = $validator->validated();
        $parts = parse_url($data['event_source_url']);
        $path = $parts['path'] ?? '/';
        if (($parts['scheme'] ?? null) !== 'https'
            || 'https://'.($parts['host'] ?? '') !== $origin
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            Log::warning('Rejected meta browser event source');
            abort(422);
        }

        $customData = array_intersect_key($data, array_flip(['value', 'currency', 'content_name', 'content_type', 'content_ids']));
        $meta->browserEvent($data['event_name'], $data['event_id'], $customData, [
            'ip' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1024),
            'fbp' => $request->input('fbp'),
            'fbc' => $request->input('fbc'),
            'url' => $origin.$path,
            'origin' => $origin,
        ]);

        return response()->json(['accepted' => true], 202);
    }
}
