<?php

use App\Http\Controllers\Api\AnalyticsWidgetsController;
use App\Http\Controllers\Api\Auth\SocialAuthController;
use App\Http\Controllers\Api\Auth\SsoAuthController;
use App\Http\Controllers\Api\BrandingController;
use App\Http\Controllers\Api\CampaignFunderController;
use App\Http\Controllers\Api\EnvironmentController;
use App\Http\Controllers\Api\LandingPagePopupController;
use App\Http\Controllers\Api\LegalPageController;
use App\Http\Controllers\Api\MarketingUnsubscribeController;
use App\Http\Controllers\Api\MetaBrowserEventController;
use App\Http\Controllers\Api\OlkooPayTestWebhookController;
use App\Http\Controllers\Api\OlkooPayLiveWebhookController;
use App\Http\Controllers\Api\ProductLandingPageController;
use App\Http\Controllers\Api\Sales\SalesFormReviewController;
use App\Http\Controllers\Api\Sales\SalesFormSubmissionController;
use App\Http\Controllers\Api\ShortLinkController;
use App\Http\Controllers\Api\StorefrontController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\ThirdPartyServiceController;
use App\Http\Controllers\Api\TokenController;
use App\Http\Controllers\MediaAssetController;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public API Routes
|--------------------------------------------------------------------------
|
| These routes are publicly accessible without authentication.
| They are loaded with the 'api' prefix but without the Sanctum
| EnsureFrontendRequestsAreStateful middleware.
|
*/

// Dedicated authenticated webhook. Defaults disabled and does not fulfill orders.
Route::post('/webhooks/olkoo-pay/test', OlkooPayTestWebhookController::class);
Route::post('/webhooks/olkoo-pay/live', OlkooPayLiveWebhookController::class);

// Public branding route - returns branding based on domain
Route::get('/branding/public', [BrandingController::class, 'getPublicBranding']);

// SSO (OIDC) sign-in for academies. redirect() initiates the IdP flow;
// callback() hands off to the tenant's /auth/switch page via a one-time token.
// This file bypasses the 'api' middleware group, so SubstituteBindings is
// listed explicitly for implicit {provider} route-model binding.
Route::middleware(['web', 'throttle:login'])->group(function () {
    Route::get('/auth/social/{provider}/redirect', [SocialAuthController::class, 'redirect'])
        ->where('provider', 'google|facebook|linkedin')
        ->name('social.auth.redirect');
    Route::get('/auth/social/{provider}/callback', [SocialAuthController::class, 'callback'])
        ->where('provider', 'google|facebook|linkedin')
        ->name('social.auth.callback');
});

Route::middleware(['throttle:login', SubstituteBindings::class])->group(function () {
    Route::get('/auth/sso/{provider}/redirect', [SsoAuthController::class, 'redirect'])->name('sso.redirect');
    Route::get('/auth/sso/callback', [SsoAuthController::class, 'callback'])->name('sso.callback');
    Route::post('/auth/sso/{provider}/acs', [SsoAuthController::class, 'samlAcs'])->name('sso.samlAcs');
    Route::get('/auth/sso/{provider}/metadata', [SsoAuthController::class, 'metadata'])->name('sso.metadata');
});

// Public environment status - returns environment info based on domain
Route::get('/environment/status', [EnvironmentController::class, 'status']);

// Public subscription status - returns subscription info based on domain
Route::get('/subscription/current', [SubscriptionController::class, 'current']);

// Public legal pages - returns published legal pages (About Us, Privacy Policy, etc.)
Route::get('/legal-pages/public/{pageType}', [LegalPageController::class, 'getPublicPage']);

// Public landing page - returns landing page configuration based on domain
Route::get('/branding/public/landing-page', [BrandingController::class, 'getPublicLandingPage']);

// Public product landing page - resolved by request domain and product slug
Route::get('/products/public/landing-page', [ProductLandingPageController::class, 'publicShow']);

// Public landing page popups - returns active popups based on domain
Route::get('/branding/public/popups', [LandingPagePopupController::class, 'publicPopups']);

// Public analytics visit tracking (guest-safe)
Route::post('/analytics/visits/track', [AnalyticsWidgetsController::class, 'trackVisit']);

// Browser events are allowlisted and rate limited. Purchases and registrations
// are sent only from the authoritative server-side completion events.
Route::get('/meta/browser-config', [MetaBrowserEventController::class, 'config'])->middleware('throttle:60,1');
Route::post('/meta/browser-events', MetaBrowserEventController::class)->middleware('throttle:30,1');

// Public KURSA funding endpoints
Route::post('/funders', [CampaignFunderController::class, 'store']);
Route::patch('/funders/{id}/payment-links', [CampaignFunderController::class, 'updatePaymentLinks']);
Route::post('/funders/webhooks/tara', [CampaignFunderController::class, 'handleTaraWebhook']);

Route::post('/webhooks/media/processing', [MediaAssetController::class, 'processingWebhook']);

// Public Sales Forms (render + submit). No authentication required.
Route::get('/sales-forms/public/{slug}', [SalesFormSubmissionController::class, 'publicShow']);
Route::get('/sales-forms/public/{slug}/reviews', [SalesFormReviewController::class, 'index'])->middleware('throttle:60,1');
Route::post('/sales-forms/public/{slug}/reviews', [SalesFormReviewController::class, 'store'])->middleware('throttle:5,10');
Route::post('/sales-forms/public/{slug}/submit', [SalesFormSubmissionController::class, 'submit']);
Route::get('/sales-forms/orders/{orderId}/checkout', [SalesFormSubmissionController::class, 'checkoutOrder']);
Route::post('/sales-forms/orders/{orderId}/continue-payment', [StorefrontController::class, 'continuePayment']);
Route::get('/storefront/orders/{orderId}/olkoo-checkout', [StorefrontController::class, 'olkooCheckoutStatus'])->whereNumber('orderId');
Route::post('/storefront/orders/{orderId}/olkoo-checkout', [StorefrontController::class, 'continuePayment'])->whereNumber('orderId');

// Short branded checkout links used in WhatsApp/email order messages.
Route::get('/short-links/{code}', [ShortLinkController::class, 'resolve']);

// Public WhatsApp config - returns WhatsApp button config based on domain
Route::get('/integrations/whatsapp/config', [ThirdPartyServiceController::class, 'getWhatsAppConfig']);

// Admin token login — no CSRF required (cross-domain admin clients like manager.getkursa.space
// cannot use cookie-based Sanctum auth since they are on a different root domain than the API).
// This endpoint authenticates and returns a Sanctum API token for Bearer auth.
// Rate-limited to blunt credential brute-force against the admin login (security audit finding).
Route::post('/admin/token-login', [TokenController::class, 'createToken'])->middleware('throttle:10,1');

// Marketing campaign one-click unsubscribe (signed link emailed with every campaign)
Route::get('/marketing/unsubscribe/{user}', [MarketingUnsubscribeController::class, '__invoke'])->name('marketing.unsubscribe')->middleware('signed');
