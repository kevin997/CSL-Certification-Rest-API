<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branding;
use App\Models\Environment;
use App\Models\SocialAuthProvider;
use App\Models\SsoProvider;
use App\Scopes\EnvironmentScope;
use App\Services\Licensing\EntitlementService;
use App\Support\Tenancy\EnvironmentContext;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * @OA\Schema(
 *     schema="Branding",
 *     required={"user_id"},
 *
 *     @OA\Property(property="id", type="integer", format="int64", example=1),
 *     @OA\Property(property="user_id", type="integer", format="int64", example=1),
 *     @OA\Property(property="company_name", type="string", example="CSL Certification", nullable=true),
 *     @OA\Property(property="logo_path", type="string", example="branding/logos/company-logo.png", nullable=true),
 *     @OA\Property(property="favicon_path", type="string", example="branding/favicons/favicon.ico", nullable=true),
 *     @OA\Property(property="primary_color", type="string", example="#3498db", nullable=true),
 *     @OA\Property(property="secondary_color", type="string", example="#2ecc71", nullable=true),
 *     @OA\Property(property="accent_color", type="string", example="#e74c3c", nullable=true),
 *     @OA\Property(property="font_family", type="string", example="Roboto, sans-serif", nullable=true),
 *     @OA\Property(property="custom_css", type="string", example=".header { background-color: #f8f9fa; }", nullable=true),
 *     @OA\Property(property="custom_js", type="string", example="console.log('Custom JS loaded');", nullable=true),
 *     @OA\Property(property="custom_domain", type="string", example="learn.mycompany.com", nullable=true),
 *     @OA\Property(property="is_active", type="boolean", example=true),
 *     @OA\Property(property="created_at", type="string", format="date-time"),
 *     @OA\Property(property="updated_at", type="string", format="date-time"),
 *     @OA\Property(
 *         property="user",
 *         ref="#/components/schemas/User"
 *     )
 * )
 */
class BrandingController extends Controller
{
    /**
     * Display the current user's branding settings.
     *
     * @return JsonResponse
     *
     * @OA\Get(
     *     path="/branding",
     *     summary="Get user's branding settings",
     *     description="Returns the authenticated user's branding settings",
     *     operationId="getUserBranding",
     *     tags={"Branding"},
     *     security={{"bearerAuth":{}}},
     *
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="data", ref="#/components/schemas/Branding")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=401,
     *         description="Unauthenticated"
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Branding settings not found"
     *     )
     * )
     */
    public function index()
    {
        $branding = Branding::where('user_id', Auth::id())->first();

        if (! $branding) {
            return response()->json([
                'status' => 'success',
                'data' => null,
                'message' => 'No branding settings found',
            ]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $branding,
        ]);
    }

    /**
     * Display a specific branding record.
     *
     * @return JsonResponse
     *
     * @OA\Get(
     *     path="/branding/{id}",
     *     summary="Get specific branding settings",
     *     description="Returns a specific branding record by ID",
     *     operationId="getBrandingById",
     *     tags={"Branding"},
     *     security={{"bearerAuth":{}}},
     *
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         description="Branding ID",
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="data", ref="#/components/schemas/Branding")
     *         )
     *     ),
     *
     *     @OA\Response(response=401, description="Unauthenticated"),
     *     @OA\Response(response=404, description="Branding not found")
     * )
     */
    public function show(int $id)
    {
        $branding = Branding::where('user_id', Auth::id())->find($id);

        if (! $branding) {
            // Try finding by environment_id if user is owner/admin
            $branding = Branding::whereHas('environment', function ($query) {
                $query->where('owner_id', Auth::id());
            })->find($id);
        }

        if (! $branding) {
            return response()->json([
                'status' => 'error',
                'message' => 'Branding not found',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => $branding,
        ]);
    }

    /**
     * Update a specific branding record.
     *
     * @return JsonResponse
     *
     * @OA\Put(
     *     path="/branding/{id}",
     *     summary="Update specific branding settings",
     *     description="Updates a specific branding record by ID",
     *     operationId="updateBrandingById",
     *     tags={"Branding"},
     *     security={{"bearerAuth":{}}},
     *
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         description="Branding ID",
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\RequestBody(
     *         description="Branding data",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="company_name", type="string", example="CSL Certification"),
     *             @OA\Property(property="logo_url", type="string", example="https://..."),
     *             @OA\Property(property="favicon_url", type="string", example="https://..."),
     *             @OA\Property(property="primary_color", type="string", example="#3498db"),
     *             @OA\Property(property="secondary_color", type="string", example="#2ecc71"),
     *             @OA\Property(property="accent_color", type="string", example="#e74c3c"),
     *             @OA\Property(property="font_family", type="string", example="Roboto, sans-serif"),
     *             @OA\Property(property="custom_css", type="string"),
     *             @OA\Property(property="custom_js", type="string"),
     *             @OA\Property(property="is_active", type="boolean", example=true)
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Branding settings updated successfully",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="message", type="string", example="Branding settings updated successfully"),
     *             @OA\Property(property="data", ref="#/components/schemas/Branding")
     *         )
     *     ),
     *
     *     @OA\Response(response=401, description="Unauthenticated"),
     *     @OA\Response(response=404, description="Branding not found"),
     *     @OA\Response(response=422, description="Validation error")
     * )
     */
    public function update(Request $request, int $id)
    {
        $branding = Branding::where('user_id', Auth::id())->find($id);

        if (! $branding) {
            // Try finding by environment_id if user is owner/admin
            $branding = Branding::whereHas('environment', function ($query) {
                $query->where('owner_id', Auth::id());
            })->find($id);
        }

        if (! $branding) {
            return response()->json([
                'status' => 'error',
                'message' => 'Branding not found',
            ], Response::HTTP_NOT_FOUND);
        }

        $hexColorRule = ['nullable', 'string', 'max:7', 'regex:/^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/'];

        $validator = Validator::make($request->all(), [
            'company_name' => 'sometimes|required|string|max:255',
            'logo_url' => 'nullable|string|url|max:500',
            'favicon_url' => 'nullable|string|url|max:500',
            'banner_url' => 'nullable|string|url|max:500',
            'primary_color' => $hexColorRule,
            'secondary_color' => $hexColorRule,
            'accent_color' => $hexColorRule,
            'font_family' => 'nullable|string|max:100',
            'custom_css' => 'nullable|string',
            'custom_js' => 'nullable|string',
            'custom_domain' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($request->has('company_name')) {
            $branding->company_name = $request->company_name;
        }

        if ($request->has('logo_url')) {
            $branding->logo_path = $request->logo_url;
        }

        if ($request->has('favicon_url')) {
            $branding->favicon_path = $request->favicon_url;
        }

        if ($request->has('banner_url')) {
            $branding->banner_path = $request->banner_url;
        }

        if ($request->has('primary_color')) {
            $branding->primary_color = $request->primary_color;
        }

        if ($request->has('secondary_color')) {
            $branding->secondary_color = $request->secondary_color;
        }

        if ($request->has('accent_color')) {
            $branding->accent_color = $request->accent_color;
        }

        if ($request->has('font_family')) {
            $branding->font_family = $request->font_family;
        }

        if ($request->has('custom_css')) {
            $branding->custom_css = $request->custom_css;
        }

        if ($request->has('custom_js')) {
            $branding->custom_js = $request->custom_js;
        }

        if ($request->has('custom_domain')) {
            $branding->custom_domain = $request->custom_domain;
        }

        if ($request->has('is_active')) {
            $branding->is_active = $request->is_active;
        }

        $branding->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Branding settings updated successfully',
            'data' => $branding,
        ]);
    }

    /**
     * Store or update branding settings.
     *
     * @return JsonResponse
     *
     * @OA\Post(
     *     path="/branding",
     *     summary="Store or update branding settings",
     *     description="Creates or updates the authenticated user's branding settings",
     *     operationId="storeBranding",
     *     tags={"Branding"},
     *     security={{"bearerAuth":{}}},
     *
     *     @OA\RequestBody(
     *         description="Branding data",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="company_name", type="string", example="CSL Certification"),
     *             @OA\Property(property="primary_color", type="string", example="#3498db"),
     *             @OA\Property(property="secondary_color", type="string", example="#2ecc71"),
     *             @OA\Property(property="accent_color", type="string", example="#e74c3c"),
     *             @OA\Property(property="font_family", type="string", example="Roboto, sans-serif"),
     *             @OA\Property(property="custom_css", type="string", example=".header { background-color: #f8f9fa; }"),
     *             @OA\Property(property="custom_js", type="string", example="console.log('Custom JS loaded');"),
     *             @OA\Property(property="custom_domain", type="string", example="learn.mycompany.com"),
     *             @OA\Property(property="is_active", type="boolean", example=true)
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Branding settings updated successfully",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="message", type="string", example="Branding settings updated successfully"),
     *             @OA\Property(property="data", ref="#/components/schemas/Branding")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=401,
     *         description="Unauthenticated"
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Validation error"
     *     )
     * )
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'company_name' => 'required|string|max:255',
            'logo_url' => 'nullable|string|url',
            'favicon_url' => 'nullable|string|url',
            'banner_url' => 'nullable|string|url',
            'primary_color' => 'nullable|string|max:7',
            'secondary_color' => 'nullable|string|max:7',
            'accent_color' => 'nullable|string|max:7',
            'font_family' => 'nullable|string|max:100',
            'custom_css' => 'nullable|string',
            'custom_js' => 'nullable|string',
            'custom_domain' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Find existing branding or create new
        $branding = Branding::firstOrNew(['user_id' => Auth::id()]);
        $branding->company_name = $request->company_name;

        // Handle logo URL
        if ($request->has('logo_url')) {
            $branding->logo_path = $request->logo_url;
        }

        // Handle favicon URL
        if ($request->has('favicon_url')) {
            $branding->favicon_path = $request->favicon_url;
        }

        // Handle banner URL
        if ($request->has('banner_url')) {
            $branding->banner_path = $request->banner_url;
        }

        // Update other fields if provided
        if ($request->has('primary_color')) {
            $branding->primary_color = $request->primary_color;
        }

        if ($request->has('secondary_color')) {
            $branding->secondary_color = $request->secondary_color;
        }

        if ($request->has('accent_color')) {
            $branding->accent_color = $request->accent_color;
        }

        if ($request->has('font_family')) {
            $branding->font_family = $request->font_family;
        }

        if ($request->has('custom_css')) {
            $branding->custom_css = $request->custom_css;
        }

        if ($request->has('custom_js')) {
            $branding->custom_js = $request->custom_js;
        }

        if ($request->has('custom_domain')) {
            $branding->custom_domain = $request->custom_domain;
        }

        if ($request->has('is_active')) {
            $branding->is_active = $request->is_active;
        } else {
            $branding->is_active = true;
        }

        $branding->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Branding settings saved successfully',
            'data' => $branding,
        ]);
    }

    /**
     * Reset branding settings to default.
     *
     * @return JsonResponse
     *
     * @OA\Post(
     *     path="/branding/reset",
     *     summary="Reset branding settings",
     *     description="Resets the authenticated user's branding settings to default values",
     *     operationId="resetBranding",
     *     tags={"Branding"},
     *     security={{"bearerAuth":{}}},
     *
     *     @OA\Response(
     *         response=200,
     *         description="Branding settings reset successfully",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="message", type="string", example="Branding settings reset successfully"),
     *             @OA\Property(property="data", ref="#/components/schemas/Branding")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=401,
     *         description="Unauthenticated"
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Branding settings not found"
     *     )
     * )
     */
    public function reset()
    {
        $branding = Branding::where('user_id', Auth::id())->first();

        if (! $branding) {
            return response()->json([
                'status' => 'error',
                'message' => 'No branding settings found',
            ], Response::HTTP_NOT_FOUND);
        }

        // Delete logo and favicon files
        if ($branding->logo_path) {
            Storage::delete($branding->logo_path);
        }

        if ($branding->favicon_path) {
            Storage::delete($branding->favicon_path);
        }

        // Delete branding record
        $branding->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Branding settings reset to default',
        ]);
    }

    /**
     * Preview branding settings.
     *
     * @return JsonResponse
     *
     * @OA\Get(
     *     path="/branding/preview",
     *     summary="Get branding preview",
     *     description="Returns a preview of the authenticated user's branding settings",
     *     operationId="getBrandingPreview",
     *     tags={"Branding"},
     *     security={{"bearerAuth":{}}},
     *
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="company_name", type="string", example="CSL Certification"),
     *                 @OA\Property(property="logo_url", type="string", example="https://example.com/storage/branding/logos/company-logo.png"),
     *                 @OA\Property(property="favicon_url", type="string", example="https://example.com/storage/branding/favicons/favicon.ico"),
     *                 @OA\Property(property="primary_color", type="string", example="#3498db"),
     *                 @OA\Property(property="secondary_color", type="string", example="#2ecc71"),
     *                 @OA\Property(property="accent_color", type="string", example="#e74c3c"),
     *                 @OA\Property(property="font_family", type="string", example="Roboto, sans-serif"),
     *                 @OA\Property(property="custom_css", type="string", example=".header { background-color: #f8f9fa; }"),
     *                 @OA\Property(property="custom_js", type="string", example="console.log('Custom JS loaded');")
     *             )
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=401,
     *         description="Unauthenticated"
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Branding settings not found"
     *     )
     * )
     */
    public function preview(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'company_name' => 'required|string|max:255',
            'logo' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'favicon' => 'nullable|image|mimes:ico,png|max:1024',
            'primary_color' => 'nullable|string|max:7',
            'secondary_color' => 'nullable|string|max:7',
            'accent_color' => 'nullable|string|max:7',
            'font_family' => 'nullable|string|max:100',
            'custom_css' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Create temporary preview data
        $preview = [
            'company_name' => $request->company_name,
            'primary_color' => $request->primary_color,
            'secondary_color' => $request->secondary_color,
            'accent_color' => $request->accent_color,
            'font_family' => $request->font_family,
            'custom_css' => $request->custom_css,
        ];

        // Handle temporary logo upload
        if ($request->hasFile('logo')) {
            $logoPath = $request->file('logo')->store('branding/previews', 'public');
            $preview['logo_url'] = $logoPath;

            // Schedule cleanup of temporary file
            Storage::deleteDirectory('branding/previews');
        }

        // Handle temporary favicon upload
        if ($request->hasFile('favicon')) {
            $faviconPath = $request->file('favicon')->store('branding/previews', 'public');
            $preview['favicon_url'] = $faviconPath;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Preview generated successfully',
            'data' => $preview,
        ]);
    }

    /**
     * Get public branding settings for a specific domain.
     *
     * @return JsonResponse
     *
     * @OA\Get(
     *     path="/branding/public",
     *     summary="Get public branding settings",
     *     description="Returns the public branding settings for a specific domain",
     *     operationId="getPublicBranding",
     *     tags={"Branding"},
     *
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="company_name", type="string", example="CSL Certification"),
     *                 @OA\Property(property="logo_url", type="string", example="https://example.com/storage/branding/logos/company-logo.png"),
     *                 @OA\Property(property="favicon_url", type="string", example="https://example.com/storage/branding/favicons/favicon.ico"),
     *                 @OA\Property(property="primary_color", type="string", example="#3498db"),
     *                 @OA\Property(property="secondary_color", type="string", example="#2ecc71"),
     *                 @OA\Property(property="accent_color", type="string", example="#e74c3c"),
     *                 @OA\Property(property="font_family", type="string", example="Roboto, sans-serif"),
     *                 @OA\Property(property="custom_css", type="string", example=".header { background-color: #f8f9fa; }"),
     *                 @OA\Property(property="custom_js", type="string", example="console.log('Custom JS loaded');")
     *             )
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=404,
     *         description="Branding settings not found or not active"
     *     )
     * )
     */
    public function getPublicBranding(Request $request)
    {
        $resolver = app(EnvironmentResolver::class);
        $context = $resolver->resolve($request);
        $domain = $context->host;
        $environment = $context->environment ?? ($context->source === EnvironmentContext::SOURCE_NONE
            ? $resolver->explicitEnvironment($request)
            : null);

        // explicitEnvironment() collapses "no such identifier" and "identifier
        // names an inactive environment" to the same null, so an inactive
        // environment is not distinguishable from an unknown one below without
        // this check. An unknown domain still falls through to the legacy
        // default-branding response; a real but inactive environment refuses.
        if (! $environment && $context->source === EnvironmentContext::SOURCE_NONE) {
            foreach (['environment_id', 'domain'] as $name) {
                $identifier = trim((string) $request->query($name, ''));

                if ($identifier !== '' && Environment::resolveByIdentifier($identifier)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Environment not found or inactive',
                    ], 404);
                }
            }
        }

        // If environment found, get branding by environment_id.
        // currentForEnvironment() deterministically returns the most recently
        // saved active row (duplicate rows previously made this pick the
        // oldest, default-valued row for anonymous visitors).
        if ($environment) {
            $branding = Branding::currentForEnvironment($environment->id);

            if ($branding) {
                // Format branding data for public use
                $publicBranding = [
                    'id' => $branding->id,
                    'company_name' => $branding->company_name,
                    'logo_url' => $branding->logo_path ?: null,
                    'favicon_url' => $branding->favicon_path ?: null,
                    'banner_url' => $branding->banner_path ?: null,
                    'homepage_mode' => $branding->homepage_mode,
                    'landing_page_published' => $branding->landing_page_enabled,
                    'seo_title' => $branding->seo_title,
                    'seo_description' => $branding->seo_description,
                    'primary_color' => $branding->primary_color,
                    'secondary_color' => $branding->secondary_color,
                    'accent_color' => $branding->accent_color,
                    'font_family' => $branding->font_family,
                    'custom_css' => $branding->custom_css,
                    'custom_js' => $branding->custom_js,
                    'environment_id' => $environment->id,
                    // KURSA Phase 9: server-authoritative branding level so the
                    // frontends render the correct "Powered by KURSA" treatment
                    // (visible / small / removed — doc §4.4). Server stays the
                    // source of truth; the UI must not decide this itself.
                    'licence_branding' => EntitlementService::for($environment)
                        ->featureLevel('kursa_branding') ?? 'visible',
                    // Public-safe: id + display name only, so the login page can
                    // render "Continue with …" without exposing client config.
                    'sso_providers' => SsoProvider::where('environment_id', $environment->id)
                        ->where('enabled', true)
                        ->get(['id', 'name']),
                    'allow_public_signup' => $environment->allow_public_signup,
                    'social_auth_providers' => SocialAuthProvider::where('environment_id', $environment->id)
                        ->where('enabled', true)
                        ->pluck('provider'),
                ];

                return response()->json([
                    'status' => 'success',
                    'data' => $publicBranding,
                    'environment' => [
                        'id' => $environment->id,
                        'name' => $environment->name,
                        'primary_domain' => $environment->primary_domain,
                        'domain_verified_at' => $environment->domain_verified_at?->toIso8601String(),
                    ],
                ]);
            }
        }

        // Fallback: Find branding by custom domain (legacy approach)
        $branding = Branding::where('custom_domain', $domain)
            ->where('is_active', true)
            ->first();

        if (! $branding) {
            // Return default branding
            return response()->json([
                'status' => 'success',
                'data' => [
                    'homepage_mode' => null,
                    'landing_page_published' => false,
                    'company_name' => 'CSL',
                    'logo_url' => null,
                    'favicon_url' => null,
                    'banner_url' => null,
                    'primary_color' => '#0db002',
                    'secondary_color' => '#38c172',
                    'accent_color' => '#e3342f',
                    'font_family' => 'Roboto, sans-serif',
                    'custom_css' => null,
                    'custom_js' => null,
                    'environment_id' => $environment?->id,
                    'allow_public_signup' => $environment?->allow_public_signup ?? false,
                    'social_auth_providers' => $environment
                        ? SocialAuthProvider::where('environment_id', $environment->id)
                            ->where('enabled', true)
                            ->pluck('provider')
                        : [],
                ],
                'environment' => $environment ? [
                    'id' => $environment->id,
                    'name' => $environment->name,
                    'primary_domain' => $environment->primary_domain,
                    'domain_verified_at' => $environment->domain_verified_at?->toIso8601String(),
                ] : null,
            ]);
        }

        // Format branding data for public use
        $publicBranding = [
            'id' => $branding->id,
            'homepage_mode' => $branding->homepage_mode,
            'landing_page_published' => $branding->landing_page_enabled,
            'company_name' => $branding->company_name,
            'logo_url' => $branding->logo_path ?: null,
            'favicon_url' => $branding->favicon_path ?: null,
            'banner_url' => $branding->banner_path ?: null,
            'seo_title' => $branding->seo_title,
            'seo_description' => $branding->seo_description,
            'primary_color' => $branding->primary_color,
            'secondary_color' => $branding->secondary_color,
            'accent_color' => $branding->accent_color,
            'font_family' => $branding->font_family,
            'custom_css' => $branding->custom_css,
            'custom_js' => $branding->custom_js,
            'environment_id' => $environment?->id,
            'allow_public_signup' => $environment?->allow_public_signup ?? false,
            'social_auth_providers' => $environment
                ? SocialAuthProvider::where('environment_id', $environment->id)
                    ->where('enabled', true)
                    ->pluck('provider')
                : [],
        ];

        return response()->json([
            'status' => 'success',
            'data' => $publicBranding,
            'environment' => $environment ? [
                'id' => $environment->id,
                'name' => $environment->name,
                'primary_domain' => $environment->primary_domain,
                'domain_verified_at' => $environment->domain_verified_at?->toIso8601String(),
            ] : null,
        ]);
    }

    /**
     * Create or update branding for a given environment.
     *
     * Route: PUT /api/environments/{id}/branding
     */
    public function upsertForEnvironment(Request $request, int $id)
    {
        $environment = Environment::findOrFail($id);

        // Authorization: only the environment's owner (or a platform admin)
        // may write its branding. The previous isTeacher() bypass let any
        // teacher write any environment's branding.
        if (! $request->user()->isAdmin() && $environment->owner_id !== $request->user()->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $hexColorRule = ['nullable', 'string', 'max:7', 'regex:/^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/'];

        $validator = Validator::make($request->all(), [
            'company_name' => 'required_without:homepage_mode|string|max:255',
            'homepage_mode' => 'sometimes|required|in:neon,classic,landing',
            'logo_url' => 'nullable|string|url|max:500',
            'favicon_url' => 'nullable|string|url|max:500',
            'banner_url' => 'nullable|string|url|max:500',
            'primary_color' => $hexColorRule,
            'secondary_color' => $hexColorRule,
            'accent_color' => $hexColorRule,
            'font_family' => 'nullable|string|max:100',
            'custom_css' => 'nullable|string',
            'custom_js' => 'nullable|string',
            'custom_domain' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Serialise concurrent upserts and self-heal duplicate rows: the old
        // firstOrNew() + save() raced (no unique constraint on
        // environment_id), which is how environments ended up with several
        // branding rows and anonymous reads returned the stale default one.
        $branding = DB::transaction(function () use ($request, $environment) {
            $existing = Branding::withoutGlobalScope(EnvironmentScope::class)
                ->where('environment_id', $environment->id)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            // Keep the most recently saved row, soft-delete any duplicates.
            $existing->slice(1)->each->delete();

            $branding = $existing->first() ?? new Branding(['environment_id' => $environment->id]);

            // Preserve original creator if already set, otherwise set to current user
            if (! $branding->exists || ! $branding->user_id) {
                $branding->user_id = Auth::id();
            }

            if ($request->has('homepage_mode')) {
                if ($request->homepage_mode === 'landing' && ! $branding->landing_page_enabled) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'homepage_mode' => ['Publish the landing page before selecting it as the homepage.'],
                    ]);
                }

                $branding->homepage_mode = $request->homepage_mode;
            }

            if ($request->has('company_name') || ! $branding->exists) {
                $branding->company_name = $request->input('company_name', $environment->name);
            }

            if ($request->has('logo_url')) {
                $branding->logo_path = $request->logo_url;
            }

            if ($request->has('favicon_url')) {
                $branding->favicon_path = $request->favicon_url;
            }

            if ($request->has('banner_url')) {
                $branding->banner_path = $request->banner_url;
            }

            if ($request->has('primary_color')) {
                $branding->primary_color = $request->primary_color;
            }

            if ($request->has('secondary_color')) {
                $branding->secondary_color = $request->secondary_color;
            }

            if ($request->has('accent_color')) {
                $branding->accent_color = $request->accent_color;
            }

            if ($request->has('font_family')) {
                $branding->font_family = $request->font_family;
            }

            if ($request->has('custom_css')) {
                $branding->custom_css = $request->custom_css;
            }

            if ($request->has('custom_js')) {
                $branding->custom_js = $request->custom_js;
            }

            if ($request->has('custom_domain')) {
                $branding->custom_domain = $request->custom_domain;
            }

            if ($request->has('is_active')) {
                $branding->is_active = $request->is_active;
            } else {
                $branding->is_active = true;
            }

            $branding->environment_id = $environment->id;
            $branding->save();

            return $branding;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Branding settings saved successfully',
            'data' => $branding,
        ]);
    }

    /**
     * Get landing page configuration for a branding record.
     *
     * @OA\Get(
     *     path="/branding/{id}/landing-page",
     *     summary="Get landing page configuration",
     *     description="Returns the landing page configuration for a specific branding record",
     *     operationId="getLandingPageConfig",
     *     tags={"Branding"},
     *     security={{"bearerAuth":{}}},
     *
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         description="Branding ID",
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="data", type="object")
     *         )
     *     ),
     *
     *     @OA\Response(response=404, description="Branding not found")
     * )
     */
    public function getLandingPageConfig(int $id)
    {
        $branding = Branding::where('user_id', Auth::id())->find($id);

        if (! $branding) {
            return response()->json([
                'status' => 'error',
                'message' => 'Branding not found',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $branding->getLandingPageConfig(),
        ]);
    }

    /**
     * Update landing page configuration for a branding record.
     *
     * @OA\Put(
     *     path="/branding/{id}/landing-page",
     *     summary="Update landing page configuration",
     *     description="Updates the landing page configuration for a specific branding record",
     *     operationId="updateLandingPageConfig",
     *     tags={"Branding"},
     *     security={{"bearerAuth":{}}},
     *
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         description="Branding ID",
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="hero_title", type="string", maxLength=255),
     *             @OA\Property(property="hero_subtitle", type="string"),
     *             @OA\Property(property="hero_background_image", type="string", maxLength=500),
     *             @OA\Property(property="hero_overlay_color", type="string", maxLength=7),
     *             @OA\Property(property="hero_overlay_opacity", type="integer", minimum=0, maximum=100),
     *             @OA\Property(property="hero_cta_text", type="string", maxLength=100),
     *             @OA\Property(property="hero_cta_url", type="string", maxLength=500),
     *             @OA\Property(property="landing_page_sections", type="array", @OA\Items(type="object")),
     *             @OA\Property(property="seo_title", type="string", maxLength=255),
     *             @OA\Property(property="seo_description", type="string")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="data", type="object"),
     *             @OA\Property(property="message", type="string")
     *         )
     *     ),
     *
     *     @OA\Response(response=404, description="Branding not found"),
     *     @OA\Response(response=422, description="Validation error")
     * )
     */
    public function updateLandingPageConfig(Request $request, int $id)
    {
        $branding = Branding::where('user_id', Auth::id())->find($id);

        if (! $branding) {
            return response()->json([
                'status' => 'error',
                'message' => 'Branding not found',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'hero_title' => 'nullable|string|max:255',
            'hero_subtitle' => 'nullable|string',
            'hero_background_image' => 'nullable|string|max:500',
            'hero_overlay_color' => 'nullable|string|max:7|regex:/^#[0-9A-Fa-f]{6}$/',
            'hero_overlay_opacity' => 'nullable|integer|min:0|max:100',
            'hero_cta_text' => 'nullable|string|max:100',
            'hero_cta_url' => 'nullable|string|max:500',
            'landing_page_sections' => 'nullable|array',
            'landing_page_sections.*.id' => 'nullable|string',
            'landing_page_sections.*.type' => 'required_with:landing_page_sections|string|in:text,features,testimonials,cta,featured_products,trust_widget,custom',
            'landing_page_sections.*.content' => 'nullable|string',
            'landing_page_sections.*.order' => 'nullable|integer',
            'landing_page_sections.*.settings' => 'nullable|array',
            'landing_page_sections.*.settings.title' => 'nullable|string|max:255',
            'landing_page_sections.*.settings.subtitle' => 'nullable|string|max:500',
            'landing_page_sections.*.settings.layout' => 'nullable|string',
            'landing_page_sections.*.settings.padding' => 'nullable|string|in:small,medium,large',
            'landing_page_sections.*.settings.background_color' => 'nullable|string|max:7',
            'landing_page_sections.*.settings.testimonials' => 'nullable|array',
            'landing_page_sections.*.settings.testimonials.*.id' => 'nullable|string',
            'landing_page_sections.*.settings.testimonials.*.name' => 'nullable|string|max:255',
            'landing_page_sections.*.settings.testimonials.*.role' => 'nullable|string|max:255',
            'landing_page_sections.*.settings.testimonials.*.content' => 'nullable|string',
            'landing_page_sections.*.settings.testimonials.*.rating' => 'nullable|integer|min:1|max:5',
            'landing_page_sections.*.settings.features' => 'nullable|array',
            'landing_page_sections.*.settings.features.*.icon' => 'nullable|string',
            'landing_page_sections.*.settings.features.*.title' => 'nullable|string|max:255',
            'landing_page_sections.*.settings.features.*.description' => 'nullable|string',
            'landing_page_sections.*.settings.maxProducts' => 'nullable|integer|min:1|max:12',
            'landing_page_sections.*.settings.primaryButtonText' => 'nullable|string|max:100',
            'landing_page_sections.*.settings.primaryButtonUrl' => 'nullable|string|max:500',
            'landing_page_sections.*.settings.secondaryButtonText' => 'nullable|string|max:100',
            'landing_page_sections.*.settings.secondaryButtonUrl' => 'nullable|string|max:500',
            'craft_page_data' => 'nullable|array',
            'seo_title' => 'nullable|string|max:255',
            'seo_description' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $branding->update($validator->validated());

        return response()->json([
            'status' => 'success',
            'data' => $branding->getLandingPageConfig(),
            'message' => 'Landing page configuration updated successfully',
        ]);
    }

    /**
     * Toggle landing page enabled status.
     *
     * @OA\Post(
     *     path="/branding/{id}/landing-page/toggle",
     *     summary="Toggle landing page",
     *     description="Enables or disables the landing page for a specific branding record",
     *     operationId="toggleLandingPage",
     *     tags={"Branding"},
     *     security={{"bearerAuth":{}}},
     *
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         description="Branding ID",
     *
     *         @OA\Schema(type="integer")
     *     ),
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *             required={"enabled"},
     *
     *             @OA\Property(property="enabled", type="boolean")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="data", type="object",
     *                 @OA\Property(property="landing_page_enabled", type="boolean")
     *             ),
     *             @OA\Property(property="message", type="string")
     *         )
     *     ),
     *
     *     @OA\Response(response=404, description="Branding not found"),
     *     @OA\Response(response=422, description="Validation error")
     * )
     */
    public function toggleLandingPage(Request $request, int $id)
    {
        $branding = Branding::where('user_id', Auth::id())->find($id);

        if (! $branding) {
            return response()->json([
                'status' => 'error',
                'message' => 'Branding not found',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'enabled' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $branding->update([
            'landing_page_enabled' => $request->boolean('enabled'),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'landing_page_enabled' => $branding->landing_page_enabled,
            ],
            'message' => $branding->landing_page_enabled
                ? 'Landing page enabled successfully'
                : 'Landing page disabled successfully',
        ]);
    }

    /**
     * Get public landing page configuration based on domain.
     *
     * @OA\Get(
     *     path="/branding/public/landing-page",
     *     summary="Get public landing page",
     *     description="Returns the public landing page configuration based on domain",
     *     operationId="getPublicLandingPage",
     *     tags={"Branding"},
     *
     *     @OA\Parameter(
     *         name="domain",
     *         in="query",
     *         description="Domain to get landing page for",
     *
     *         @OA\Schema(type="string")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *
     *         @OA\JsonContent(
     *             type="object",
     *
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="data", type="object")
     *         )
     *     ),
     *
     *     @OA\Response(response=404, description="Landing page not found or not enabled")
     * )
     */
    public function getPublicLandingPage(Request $request)
    {
        $resolver = app(EnvironmentResolver::class);
        $context = $resolver->resolve($request);
        $domain = $context->host;
        $environment = $context->environment ?? ($context->source === EnvironmentContext::SOURCE_NONE
            ? $resolver->explicitEnvironment($request)
            : null);

        if (! $environment) {
            return response()->json([
                'status' => 'error',
                'message' => 'Environment not found for domain',
            ], 404);
        }

        // Get branding with landing page enabled (most recently saved row wins,
        // consistent with Branding::currentForEnvironment()).
        $branding = Branding::withoutGlobalScope(EnvironmentScope::class)
            ->where('environment_id', $environment->id)
            ->where('landing_page_enabled', true)
            ->where('is_active', true)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        if (! $branding) {
            return response()->json([
                'status' => 'error',
                'message' => 'Landing page not enabled for this environment',
                'data' => [
                    'enabled' => false,
                ],
            ], 404);
        }

        // Return landing page config with branding
        $config = $branding->getLandingPageConfig();

        // Get active popups
        $popups = $branding->popups()
            ->currentlyActive()
            ->get([
                'id', 'title', 'content', 'trigger_type', 'trigger_value',
                'display_frequency', 'position', 'size',
                'background_color', 'text_color', 'overlay_color', 'overlay_opacity',
                'cta_text', 'cta_url', 'cta_button_color', 'image_url',
            ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'enabled' => true,
                'landing_page' => $config,
                'popups' => $popups,
                'branding' => [
                    'company_name' => $branding->company_name,
                    'logo_url' => $branding->logo_path,
                    'banner_url' => $branding->banner_path,
                    'primary_color' => $branding->primary_color,
                    'secondary_color' => $branding->secondary_color,
                    'accent_color' => $branding->accent_color,
                    'font_family' => $branding->font_family,
                ],
            ],
            'environment' => [
                'id' => $environment->id,
                'name' => $environment->name,
            ],
        ]);
    }
}
