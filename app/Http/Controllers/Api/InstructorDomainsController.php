<?php

namespace App\Http\Controllers\Api;

use App\Support\Tenancy\EnvironmentResolver;
use App\Support\Tenancy\TenantUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InstructorDomainsController
{
    public function __invoke(Request $request): JsonResponse
    {
        // academy.staff already checked staff membership in this exact context.
        $space = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE)->environment;
        $verified = TenantUrl::isLive($space);

        return response()->json(['data' => [
            'primary_domain' => $space->primary_domain,
            'primary_verified' => $verified,
            'additional_domains' => array_values(array_filter($space->additional_domains ?? [], 'is_string')),
            'fallback_url' => $verified ? null : TenantUrl::to($space),
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }
}
