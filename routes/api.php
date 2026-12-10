<?php

use App\Http\Controllers\Api\AcademyActivityController;
use App\Http\Controllers\Api\AcademyWhatsAppController;
use App\Http\Controllers\Api\AcademyWorkflowController;
use App\Http\Controllers\Api\ActivityCompletionController;
use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\Admin\AuditLogController;
use App\Http\Controllers\Api\Admin\CentralizedTransactionController;
use App\Http\Controllers\Api\Admin\CommissionController;
use App\Http\Controllers\Api\Admin\DomainVerificationController;
use App\Http\Controllers\Api\Admin\EnvironmentPaymentConfigController;
use App\Http\Controllers\Api\Admin\PasswordLinkController;
use App\Http\Controllers\Api\Admin\SystemDashboardController;
use App\Http\Controllers\Api\Admin\TaraPayoutController;
use App\Http\Controllers\Api\Admin\WahaSessionController;
use App\Http\Controllers\Api\Admin\WithdrawalRequestController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AnalyticsWidgetsController;
use App\Http\Controllers\Api\AssignmentContentController;
use App\Http\Controllers\Api\AssignmentSubmissionController;
use App\Http\Controllers\Api\Auth\AcademySwitchController;
use App\Http\Controllers\Api\Auth\EnvironmentRegistrationController;
use App\Http\Controllers\Api\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\Auth\IdpForgotPasswordController;
use App\Http\Controllers\Api\Auth\RegisterController;
use App\Http\Controllers\Api\Auth\ResetPasswordController;
use App\Http\Controllers\Api\BillingPaymentGatewayController;
use App\Http\Controllers\Api\BlockController;
use App\Http\Controllers\Api\BrandingController;
use App\Http\Controllers\Api\CertificateContentController;
use App\Http\Controllers\Api\CertificateController;
use App\Http\Controllers\Api\CertificateTemplateController;
use App\Http\Controllers\Api\Chat\DiscussionController;
use App\Http\Controllers\Api\Chat\MessageController;
use App\Http\Controllers\Api\ChatAnalyticsController;
use App\Http\Controllers\Api\ChatArchivalController;
use App\Http\Controllers\Api\ChatSearchController;
use App\Http\Controllers\Api\CourseBuilderController;
use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\CourseSectionController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DigitalProductController;
use App\Http\Controllers\Api\DocumentAccessController;
use App\Http\Controllers\Api\DocumentationContentController;
use App\Http\Controllers\Api\DocumentUploadController;
use App\Http\Controllers\Api\EnrollmentAnalyticsController;
use App\Http\Controllers\Api\EnrollmentCodeController;
use App\Http\Controllers\Api\EnrollmentController;
use App\Http\Controllers\Api\EnvironmentAnalyticsController;
use App\Http\Controllers\Api\EnvironmentController;
use App\Http\Controllers\Api\EnvironmentCredentialsController;
use App\Http\Controllers\Api\EnvironmentLiveSettingsController;
use App\Http\Controllers\Api\EnvironmentMembershipController;
use App\Http\Controllers\Api\EnvironmentUserController;
use App\Http\Controllers\Api\EventContentController;
use App\Http\Controllers\Api\FeedbackContentController;
use App\Http\Controllers\Api\FeedbackSubmissionController;
use App\Http\Controllers\Api\FileController;
use App\Http\Controllers\Api\FinanceController;
use App\Http\Controllers\Api\Instructor\EarningsController;
use App\Http\Controllers\Api\Instructor\PaymentConfigController;
use App\Http\Controllers\Api\Instructor\WithdrawalController;
use App\Http\Controllers\Api\InstructorAssistantController;
use App\Http\Controllers\Api\IntegrationInterestController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\LandingPagePopupController;
use App\Http\Controllers\Api\LearnerController;
use App\Http\Controllers\Api\LearnerDeviceController;
use App\Http\Controllers\Api\LegalPageController;
use App\Http\Controllers\Api\LessonContentController;
use App\Http\Controllers\Api\LessonDiscussionController;
use App\Http\Controllers\Api\LessonQuestionResponseController;
use App\Http\Controllers\Api\LicenceController;
use App\Http\Controllers\Api\LinkPreviewController;
use App\Http\Controllers\Api\LiveKitWebhookController;
use App\Http\Controllers\Api\LiveSessionController;
use App\Http\Controllers\Api\LiveSessionTokenController;
use App\Http\Controllers\Api\MarketingAutomationController;
use App\Http\Controllers\Api\MarketplaceController;
use App\Http\Controllers\Api\MeasurementDestinationController;
use App\Http\Controllers\Api\Onboarding\DemoOnboardingController;
use App\Http\Controllers\Api\Onboarding\OnboardingController;
use App\Http\Controllers\Api\Onboarding\StandaloneOnboardingController;
use App\Http\Controllers\Api\Onboarding\SupportedOnboardingController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OrderPaymentLinkController;
use App\Http\Controllers\Api\PaymentGatewayController;
use App\Http\Controllers\Api\PersonalizationRequestController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\PlatformPaymentController;
use App\Http\Controllers\Api\ProductAssetController;
use App\Http\Controllers\Api\ProductCategoryController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductLandingPageController;
use App\Http\Controllers\Api\ProductReviewController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PushSubscriptionController;
use App\Http\Controllers\Api\QuestionController;
use App\Http\Controllers\Api\QuizContentController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\ReferralEnvironmentController;
use App\Http\Controllers\Api\ReorderVideoCatalogueController;
use App\Http\Controllers\Api\Sales\AuthController;
use App\Http\Controllers\Api\Sales\SalesAgentController;
use App\Http\Controllers\Api\Sales\SalesDashboardController;
use App\Http\Controllers\Api\Sales\SalesFormCampaignAudienceController;
use App\Http\Controllers\Api\Sales\SalesFormController;
use App\Http\Controllers\Api\Sales\SalesFormSubmissionController;
use App\Http\Controllers\Api\SellerPanelController;
use App\Http\Controllers\Api\SessionAuthController;
use App\Http\Controllers\Api\SocialAuthSettingsController;
use App\Http\Controllers\Api\SsoProviderController;
use App\Http\Controllers\Api\StorefrontController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\SubscriptionProductController;
use App\Http\Controllers\Api\TeacherReferralController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\TemplateActivityQuestionController;
use App\Http\Controllers\Api\TemplateController;
use App\Http\Controllers\Api\TextContentController;
use App\Http\Controllers\Api\ThirdPartyServiceController;
use App\Http\Controllers\Api\TokenController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\UserNotificationController;
use App\Http\Controllers\Api\ValidationController;
use App\Http\Controllers\Api\VideoContentController;
use App\Http\Controllers\Api\VideoHandInContentController;
use App\Http\Controllers\MediaAssetController;
use App\Http\Controllers\QuizSubmissionController;
use App\Mail\QueueFailureNotification;
use App\Models\Environment;
use App\Models\EnvironmentUser;
use App\Support\EffectiveAuthContext;
use App\Support\Tenancy\TenantUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->post('/broadcasting/auth', function (Request $request) {
    return Broadcast::auth($request);
});

// Health check endpoint for monitoring and deployment verification
require __DIR__.'/temporary-course-access.php';

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'timestamp' => now()->toIso8601String(),
        'environment' => config('app.env'),
        'version' => config('app.version', '1.0.0'),
    ]);
});

// Onboarding Routes
Route::prefix('onboarding')->group(function () {
    // Standalone plan onboarding
    Route::post('/standalone', [StandaloneOnboardingController::class, 'store']);

    // Supported plan onboarding
    Route::post('/supported', [SupportedOnboardingController::class, 'store']);

    // Demo plan onboarding
    Route::post('/demo', [DemoOnboardingController::class, 'store']);

    // Personalized plan onboarding
    Route::post('/personalization', [PersonalizationRequestController::class, 'store']);

    // Get available plans
    Route::get('/plans', [PlanController::class, 'getOnboardingPlans']);
    Route::post('/referral/validate', [ReferralController::class, 'validate']);
    Route::post('/teacher-referral/validate', [TeacherReferralController::class, 'validateCode'])
        ->middleware('throttle:30,1');

    // Validation routes.
    //
    // NOTE: none of these carry a licence gate. They are anonymous, pre-signup
    // availability checks — there is no environment yet to scope an entitlement
    // against, so CheckPlanFeature would always fail open here anyway (see
    // CheckPlanFeature::handle()). The real custom_domain entitlement is
    // enforced on the authenticated /api/domains/validate route below.
    Route::post('/validate-email', [OnboardingController::class, 'validateEmail']);
    Route::post('/validate-domain', [OnboardingController::class, 'validateDomain']);
    Route::post('/validate', [OnboardingController::class, 'validate']);

    // KURSA licensing (Phase 4): no-card public onboarding — provisions the
    // environment + Free/Trial licence and emails a password-set link.
    Route::post('/free', [LicenceController::class, 'onboardFree'])
        ->middleware('throttle:20,1');
    Route::post('/trial', [LicenceController::class, 'onboardTrial'])
        ->middleware('throttle:20,1');
});

// KURSA licensing (Phase 4): public, throttled licence checkout lifecycle.
// createCheckout works both authenticated (existing-env upgrade) and public
// (anonymous new-env onboarding); pay & status are always public.
Route::prefix('licence-checkouts')->group(function () {
    Route::post('/', [LicenceController::class, 'createCheckout'])
        ->middleware('throttle:30,1');
    Route::post('/{uuid}/pay', [LicenceController::class, 'pay'])
        ->middleware('throttle:30,1');
    Route::get('/{uuid}/status', [LicenceController::class, 'checkoutStatus'])
        ->middleware('throttle:60,1');
    Route::post('/{uuid}/sign-in-link', [LicenceController::class, 'signInLink'])
        ->middleware('throttle:30,1');
});

// KURSA licensing (Phase 4): owner/admin-gated environment licence management.
Route::middleware(['auth:sanctum', 'environment.required'])->group(function () {
    Route::get('/environment-licences/current', [LicenceController::class, 'current']);
    Route::post('/environment-licences/trial', [LicenceController::class, 'startTrial']);
    Route::post('/environment-licences/cancel', [LicenceController::class, 'cancel']);
});

Route::middleware('auth:sanctum')->get('/teacher-referrals/me', [TeacherReferralController::class, 'mine']);

// Queue status endpoint
Route::get('/health/queue', function () {
    $queueSize = DB::table('jobs')->count();
    $failedJobs = DB::table('failed_jobs')->count();

    $status = $failedJobs > 0 ? 'warning' : 'ok';

    $queueData = [
        'status' => $status,
        'timestamp' => now()->toIso8601String(),
        'queue_size' => $queueSize,
        'failed_jobs' => $failedJobs,
        'driver' => config('queue.default'),
        'queues' => ['default', 'emails', 'notifications'],
    ];

    // Send notification email if there are failed jobs
    if ($failedJobs > 0) {
        // Check if we've already sent a notification recently (within the last hour)
        $cacheKey = 'queue_failure_notification_sent';
        if (! cache()->has($cacheKey)) {
            // Send the email notification
            Mail::to('kevinliboire@gmail.com')
                ->send(new QueueFailureNotification($queueData));

            // Cache the notification to prevent sending too many emails
            cache()->put($cacheKey, now(), now()->addHour());
        }
    }

    return response()->json($queueData);
});

Route::get('/debug/environments', function () {
    $environments = Environment::where('is_active', true)
        ->get(['id', 'name', 'primary_domain', 'additional_domains']);

    return response()->json([
        'current_domain' => request()->getHost(),
        'environments' => $environments,
    ]);
});

// User authentication routes
Route::get('/user', function (Request $request) {
    $user = $request->user();

    // Cookie-session auth: environment context is stored in session.
    $sessionEnvironmentId = session('current_environment_id');

    // Extract environment ID from token abilities
    $token = $request->bearerToken();
    $tokenModel = null;
    $isMarketplaceToken = false;

    if (is_string($token) && $token !== '' && str_contains($token, '|')) {
        $tokenId = explode('|', $token)[0];
        $tokenModel = $user->tokens()->find($tokenId);
    }

    if ($tokenModel) {
        $abilities = $tokenModel->abilities;
        $environmentId = null;
        $isMarketplaceToken = in_array('marketplace', $abilities);

        // Find environment_id in abilities
        foreach ($abilities as $ability) {
            if (strpos($ability, 'environment_id:') === 0) {
                $environmentId = (int) substr($ability, strlen('environment_id:'));
                break;
            }
        }

    } else {
        $environmentId = $sessionEnvironmentId ? (int) $sessionEnvironmentId : null;
    }

    $authContext = EffectiveAuthContext::for($user, $environmentId);

    $isAccountSetup = null;
    if ($environmentId) {
        $pivotValue = EnvironmentUser::where('environment_id', $environmentId)
            ->where('user_id', $user->id)
            ->value('is_account_setup');
        $isAccountSetup = $pivotValue === null ? null : (bool) $pivotValue;
    }

    $responseUser = $user->toArray();
    $responseUser['role'] = $authContext['role'];

    $response = array_merge($responseUser, [
        'user' => $responseUser,
        'environment_id' => $environmentId,
        'is_account_setup' => $isAccountSetup,
    ], $authContext);

    // For marketplace tokens, include the user's owned environment details
    if ($isMarketplaceToken) {
        $ownedEnv = Environment::where('owner_id', $user->id)->first();
        $response['environment'] = $ownedEnv ? [
            'id' => $ownedEnv->id,
            'name' => $ownedEnv->name,
            'primary_domain' => $ownedEnv->primary_domain,
            // The address the academy actually answers on today (see TenantUrl).
            'url' => TenantUrl::base($ownedEnv),
            'logo_url' => $ownedEnv->logo_url,
        ] : null;
    }

    return response()->json($response);
})->middleware('auth:sanctum');

Route::get('/session/user', function (Request $request) {
    $user = $request->user();

    // Cookie-session auth: environment context is stored in session.
    $sessionEnvironmentId = session('current_environment_id');

    // Extract environment ID from token abilities
    $token = $request->bearerToken();
    $tokenModel = null;

    if (is_string($token) && $token !== '' && str_contains($token, '|')) {
        $tokenId = explode('|', $token)[0];
        $tokenModel = $user->tokens()->find($tokenId);
    }

    if ($tokenModel) {
        $abilities = $tokenModel->abilities;
        $environmentId = null;

        // Find environment_id in abilities
        foreach ($abilities as $ability) {
            if (strpos($ability, 'environment_id:') === 0) {
                $environmentId = (int) substr($ability, strlen('environment_id:'));
                break;
            }
        }

    } else {
        $environmentId = $sessionEnvironmentId ? (int) $sessionEnvironmentId : null;
    }

    $authContext = EffectiveAuthContext::for($user, $environmentId);
    $responseUser = $user->toArray();
    $responseUser['role'] = $authContext['role'];

    return response()->json(array_merge($responseUser, [
        'user' => $responseUser,
        'environment_id' => $environmentId,
    ], $authContext));
})->middleware('auth:sanctum');

// API Authentication Routes
Route::post('/auth/environment-register', [EnvironmentRegistrationController::class, 'store'])
    ->middleware('throttle:login');
Route::post('/register', [RegisterController::class, 'register'])->middleware('throttle:login');
// Password reset routes with rate limiting
Route::middleware(['throttle:reset'])->group(function () {
    Route::post('/forgot-password', [ForgotPasswordController::class, 'sendResetLinkEmail']);
    Route::post('/reset-password', [ResetPasswordController::class, 'reset']);

    // IDP 4-digit OTP forgot password routes
    Route::prefix('idp')->group(function () {
        Route::post('/forgot-password/send-otp', [IdpForgotPasswordController::class, 'sendOtp']);
        Route::post('/forgot-password/verify-otp', [IdpForgotPasswordController::class, 'verifyOtp']);
        Route::post('/forgot-password/reset', [IdpForgotPasswordController::class, 'resetPassword']);
    });
});

// Token management routes
// Authentication endpoints with rate limiting
Route::middleware(['throttle:login'])->group(function () {
    // Custom-domain browsers use bearer login on every plan. Feature checks belong on the protected operation.
    Route::post('/tokens', [TokenController::class, 'createToken']);

    Route::post('/session/login', [SessionAuthController::class, 'login']);
    Route::post('/session/logout', [SessionAuthController::class, 'logout'])->middleware('auth:sanctum');
    Route::post('/session/marketplace-token', [SessionAuthController::class, 'marketplaceToken'])->middleware('auth:sanctum');
});

Route::delete('/tokens', [TokenController::class, 'revokeTokens'])->middleware('auth:sanctum');

// Environment Membership Routes (Identity Unification - Story 3)
// Unguarded: these decide which environment the caller belongs to, so they run
// before any environment is bound. Setup-account is the same -- an invited user
// sets their password from a link, with no binding yet.
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/environments/{id}/join', [EnvironmentMembershipController::class, 'join']);
    Route::delete('/environments/{id}/leave', [EnvironmentMembershipController::class, 'leave']);
    Route::get('/user/environments', [EnvironmentMembershipController::class, 'myEnvironments']);
    Route::put('/environment-users/setup-account', [EnvironmentUserController::class, 'setupAccount']);
});

// Academy Switch Routes (Cross-domain authentication for academy switching)
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/academy-switch-token', [AcademySwitchController::class, 'generateSwitchToken']);
});
// Public endpoint for validating switch tokens (called by target domain)
Route::post('/auth/validate-switch-token', [AcademySwitchController::class, 'validateSwitchToken']);

// Sales Platform Authentication Routes
Route::post('/admin/sales/tokens', [AuthController::class, 'login']);
Route::get('/admin/sales/user', [AuthController::class, 'user'])->middleware('auth:sanctum');
Route::post('/admin/sales/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

// Environment routes
Route::get('/current-environment', [EnvironmentController::class, 'getCurrentEnvironment']);
Route::get('/public/environments', [EnvironmentController::class, 'publicIndex']);

// Public Plan routes
Route::get('/public/plans', [PlanController::class, 'index']);
Route::get('/public/plans/{id}', [PlanController::class, 'show']);
Route::get('/public/plans/type/{type}', [PlanController::class, 'getByType']);
Route::post('/public/plans/compare', [PlanController::class, 'compare']);

// Public Tax Rate route (for onboarding)
Route::post('/public/tax-rate', [OnboardingController::class, 'getTaxRate']);
// Environment management routes
Route::middleware(['auth:sanctum', 'environment.required'])->group(function () {
    Route::apiResource('environments', EnvironmentController::class);
    Route::get('environments/{id}/users', [EnvironmentController::class, 'getUsers']);
    Route::post('environments/{id}/users', [EnvironmentController::class, 'addUser'])->middleware('licence.limit:admin_seats');
    Route::delete('environments/{id}/users/{userId}', [EnvironmentController::class, 'removeUser']);
    Route::put('environments/{id}/demo-status', [EnvironmentController::class, 'updateDemoStatus']);
    Route::put('environments/{id}/owner-password', [EnvironmentController::class, 'updateOwnerPassword']);
    Route::put('environments/{id}/users/{userId}/password', [EnvironmentController::class, 'updateUserPassword']);

    // Environment credentials routes
    Route::get('environment-credentials/{environmentId}', [EnvironmentCredentialsController::class, 'show']);
    Route::put('environment-credentials/{environmentId}', [EnvironmentCredentialsController::class, 'update']);
    Route::delete('environment-credentials/{environmentId}', [EnvironmentCredentialsController::class, 'destroy']);
});

// Dashboard Routes
Route::middleware(['auth:sanctum', 'environment.required'])->group(function () {
    // Dashboard data
    Route::get('/dashboard', [DashboardController::class, 'getDashboardData'])->middleware('academy.staff');
});

// Sales Dashboard Routes
Route::middleware(['auth:sanctum', 'environment.required'])->group(function () {
    // Admin dashboard stats
    Route::get('/sales/admin/stats', [SalesDashboardController::class, 'getAdminStats']);

    // Sales agent dashboard stats
    Route::get('/sales/agent/stats', [SalesDashboardController::class, 'getAgentStats']);

    // Performance by period
    Route::get('/sales/performance', [SalesDashboardController::class, 'getPerformanceByPeriod']);

    // Referral listing and creation
    Route::get('/sales/admin/referrals', [ReferralController::class, 'index']);
    Route::post('/sales/admin/referrals', [ReferralController::class, 'store']);

    // Referral statistics (must come before wildcard routes)
    Route::get('/sales/admin/referrals/stats', [ReferralController::class, 'getStats']);

    // Validate referral code
    Route::post('/sales/admin/referrals/validate', [ReferralController::class, 'validate']);

    // Individual referral operations (wildcard routes come last)
    Route::get('/sales/admin/referrals/{id}', [ReferralController::class, 'show']);
    Route::put('/sales/admin/referrals/{id}', [ReferralController::class, 'update']);
    Route::delete('/sales/admin/referrals/{id}', [ReferralController::class, 'destroy']);

    // Customer management routes
    Route::get('/sales/admin/customers', [App\Http\Controllers\Api\Sales\CustomerController::class, 'index']);
    Route::get('/sales/admin/customers/stats', [App\Http\Controllers\Api\Sales\CustomerController::class, 'getStats']);
    Route::get('/sales/admin/customers/{id}', [App\Http\Controllers\Api\Sales\CustomerController::class, 'show']);
    Route::put('/sales/admin/customers/{id}', [App\Http\Controllers\Api\Sales\CustomerController::class, 'update']);
    Route::delete('/sales/admin/customers/{id}', [App\Http\Controllers\Api\Sales\CustomerController::class, 'destroy']);
});

// Sales Agent Management Routes
Route::middleware(['auth:sanctum', 'environment.required'])->group(function () {
    // Sales agent listing and creation
    Route::get('/sales/admin/agents', [SalesAgentController::class, 'index']);
    Route::post('/sales/admin/agents', [SalesAgentController::class, 'store']);
    Route::get('/sales/admin/agents/{id}', [SalesAgentController::class, 'show']);
    Route::put('/sales/admin/agents/{id}', [SalesAgentController::class, 'update']);
    Route::delete('/sales/admin/agents/{id}', [SalesAgentController::class, 'destroy']);
    Route::get('/sales/admin/agents/{id}/performance', [SalesAgentController::class, 'getPerformance']);
    Route::get('/sales/admin/agents/{id}/referrals', [SalesAgentController::class, 'getReferrals']);
});

// Template Management Routes
// `device.active` also covers the learner-facing data endpoints in this group
// (my-enrollments, my-orders, digital products), not just routes/learner.php.
Route::middleware(['auth:sanctum', 'environment.required', 'device.active'])->group(function () {

    // Invoice routes
    Route::get('/invoices', [InvoiceController::class, 'index']);
    Route::get('/invoices/{id}', [InvoiceController::class, 'show']);
    Route::post('/invoices', [InvoiceController::class, 'generateMonthlyInvoices']);
    Route::post('/invoices/{id}/pay', [InvoiceController::class, 'initiatePayment']);
    Route::put('/invoices/{id}', [InvoiceController::class, 'markAsPaid']);
    Route::get('/invoices/{id}/download', [InvoiceController::class, 'downloadPDF']);

    // Product review moderation routes
    Route::get('/product-reviews', [ProductReviewController::class, 'index'])->middleware('academy.staff');
    Route::put('/product-reviews/{id}', [ProductReviewController::class, 'update'])->middleware('academy.staff');
    Route::delete('/product-reviews/{id}', [ProductReviewController::class, 'destroy'])->middleware('academy.staff');

    // Template routes
    Route::get('/templates', [TemplateController::class, 'index']);
    Route::post('/templates', [TemplateController::class, 'store']);
    Route::get('/templates/{id}', [TemplateController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':template,id');
    Route::put('/templates/{id}', [TemplateController::class, 'update']);
    Route::delete('/templates/{id}', [TemplateController::class, 'destroy']);
    Route::post('/templates/{id}/duplicate', [TemplateController::class, 'duplicate']);
    Route::post('/templates/{id}/import-blocks', [TemplateController::class, 'importBlocks']);
    Route::post('/templates/{id}/sell', [MarketplaceController::class, 'sellTemplate']);

    // Seller Panel (BFF proxy to Marketplace API)
    Route::prefix('seller-panel')->group(function () {
        Route::get('/dashboard', [SellerPanelController::class, 'dashboard']);
        Route::get('/orders', [SellerPanelController::class, 'orders']);
        Route::get('/orders/{id}', [SellerPanelController::class, 'orderShow']);
        Route::get('/listings', [SellerPanelController::class, 'listings']);
        Route::put('/listings/{id}', [SellerPanelController::class, 'updateListing']);
        Route::delete('/listings/{id}', [SellerPanelController::class, 'deleteListing']);

        Route::get('/categories', [SellerPanelController::class, 'categories']);
        Route::post('/categories', [SellerPanelController::class, 'storeCategory']);
        Route::put('/categories/{id}', [SellerPanelController::class, 'updateCategory']);
        Route::delete('/categories/{id}', [SellerPanelController::class, 'deleteCategory']);
    });

    // Block routes
    Route::get('/templates/{templateId}/blocks', [BlockController::class, 'index'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':template,templateId');
    Route::post('/templates/{templateId}/blocks', [BlockController::class, 'store']);
    Route::get('/blocks/{id}', [BlockController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':block,id');
    Route::put('/blocks/{id}', [BlockController::class, 'update']);
    Route::delete('/blocks/{id}', [BlockController::class, 'destroy']);
    Route::post('/templates/{templateId}/blocks/reorder', [BlockController::class, 'reorder']);
    Route::post('/templates/{templateId}/blocks/batch', [BlockController::class, 'batchStore']);

    // Activity routes
    Route::get('/blocks/{blockId}/activities', [ActivityController::class, 'index'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':block,blockId');
    Route::post('/blocks/{blockId}/activities', [ActivityController::class, 'store']);
    Route::get('/blocks/activities/{id}', [ActivityController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,id');
    Route::put('/blocks/activities/{id}', [ActivityController::class, 'update']);
    Route::delete('/blocks/activities/{id}', [ActivityController::class, 'destroy']);
    Route::delete('/blocks/{blockId}/activities/batch', [ActivityController::class, 'batchDestroy']);
    Route::post('/blocks/activities/{id}/duplicate', [ActivityController::class, 'duplicate']);
    Route::post('/blocks/{id}/duplicate', [BlockController::class, 'duplicate']);
    Route::post('/blocks/{blockId}/import-activities', [BlockController::class, 'importActivities']);
    Route::post('/blocks/{blockId}/activities/reorder', [ActivityController::class, 'reorder']);
    Route::get('/blocks/activities/{id}/has-content', [ActivityController::class, 'hasContent'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,id');
    Route::patch('/blocks/activities/{id}/change-type', [ActivityController::class, 'changeType']);

    // Content Type routes
    // Text Content routes
    Route::post('/activities/{activityId}/text', [TextContentController::class, 'store']);
    Route::get('/activities/{activityId}/text', [TextContentController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::put('/activities/{activityId}/text', [TextContentController::class, 'update']);
    Route::delete('/activities/{activityId}/text', [TextContentController::class, 'destroy']);

    // Video Content routes
    Route::post('/activities/{activityId}/video', [VideoContentController::class, 'store']);
    Route::get('/activities/{activityId}/video', [VideoContentController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::put('/activities/{activityId}/video', [VideoContentController::class, 'update']);
    Route::put('/activities/{activityId}/video/order', ReorderVideoCatalogueController::class)
        ->whereNumber('activityId');
    Route::delete('/activities/{activityId}/video', [VideoContentController::class, 'destroy']);
    Route::delete('/activities/{activityId}/video/{videoContentId}', [VideoContentController::class, 'destroyVideo']);

    // Quiz Content routes
    Route::post('/activities/{activityId}/quiz', [QuizContentController::class, 'store']);
    Route::get('/activities/{activityId}/quiz', [QuizContentController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::put('/activities/{activityId}/quiz', [QuizContentController::class, 'update']);
    Route::delete('/activities/{activityId}/quiz', [QuizContentController::class, 'destroy']);

    // Question routes for individual question management
    Route::get('/activities/{activityId}/questions', [QuestionController::class, 'index'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::post('/activities/{activityId}/questions', [QuestionController::class, 'store']);
    Route::put('/activities/{activityId}/questions/{questionId}', [QuestionController::class, 'update']);
    Route::delete('/activities/{activityId}/questions/{questionId}', [QuestionController::class, 'destroy']);

    // Template activity question routes for browsing and importing questions
    Route::get('/templates/{templateId}/questions', [TemplateActivityQuestionController::class, 'getTemplateQuestions'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':template,templateId');
    Route::post('/activities/{activityId}/import-questions', [TemplateActivityQuestionController::class, 'importQuestions']);

    // Lesson Content routes
    Route::post('/activities/{activityId}/lesson', [LessonContentController::class, 'store']);
    Route::get('/activities/{activityId}/lesson', [LessonContentController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::put('/activities/{activityId}/lesson', [LessonContentController::class, 'update']);
    Route::delete('/activities/{activityId}/lesson', [LessonContentController::class, 'destroy']);

    // Lesson Question Response routes

    // Quiz Submission Routes
    Route::post('/quiz/{quizContentId}/submissions', [QuizSubmissionController::class, 'store'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':quiz,quizContentId');
    Route::get('/quiz/{quizContentId}/submissions', [QuizSubmissionController::class, 'index'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':quiz,quizContentId');
    Route::get('/quiz/{quizContentId}/user/submissions', [QuizSubmissionController::class, 'getUserSubmissions'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':quiz,quizContentId');
    Route::get('/quiz/submissions/{submissionId}', [QuizSubmissionController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':quiz_submission,submissionId');
    Route::get('/enrollments/{enrollmentId}/quiz-submissions', [QuizSubmissionController::class, 'getByEnrollment'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':enrollment,enrollmentId');

    // Assessment Violation Routes
    Route::post('/quiz/submissions/{submissionId}/violations', [QuizSubmissionController::class, 'logViolation'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':quiz_submission,submissionId');
    Route::get('/quiz/submissions/{submissionId}/violations', [QuizSubmissionController::class, 'getViolations'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':quiz_submission,submissionId');

    Route::get('/lessons/{lessonId}/responses', [LessonQuestionResponseController::class, 'getResponses'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':lesson,lessonId');

    // Assignment Content routes
    Route::post('/activities/{activityId}/assignment', [AssignmentContentController::class, 'store']);
    Route::get('/activities/{activityId}/assignment', [AssignmentContentController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::put('/activities/{activityId}/assignment', [AssignmentContentController::class, 'update']);
    Route::delete('/activities/{activityId}/assignment', [AssignmentContentController::class, 'destroy']);

    // Assignment Submission routes
    Route::get('/activities/{activityId}/submissions', [AssignmentSubmissionController::class, 'index'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::post('/activities/{activityId}/submissions', [AssignmentSubmissionController::class, 'store'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    // Files go into the private document store first; the submission then
    // references them by uuid. No Cloudinary URL ever reaches the browser.
    Route::post('/activities/{activityId}/submission-files', [AssignmentSubmissionController::class, 'uploadFile'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::get('/activities/{activityId}/submissions/{submissionId}', [AssignmentSubmissionController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::put('/activities/{activityId}/submissions/{submissionId}/grade', [AssignmentSubmissionController::class, 'grade']);

    // Documentation Content routes
    Route::post('/activities/{activityId}/documentation', [DocumentationContentController::class, 'store']);
    Route::get('/activities/{activityId}/documentation', [DocumentationContentController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    // Documents: upload into our storage, then read only through the protected
    // endpoint. No public URL ever reaches the browser.
    Route::post('/documents', [DocumentUploadController::class, 'store']);
    Route::get('/documents/{uuid}/content', [DocumentAccessController::class, 'show']);
    Route::get('/documents/{uuid}/form-content', [DocumentAccessController::class, 'form']);

    // Link previews: the API reads a pasted URL's Open Graph metadata so the
    // web app can show a card instead of a bare link. Rate limited because it
    // reaches out to the public internet on the caller's behalf.
    Route::post('/link-previews', [LinkPreviewController::class, 'store'])->middleware('throttle:60,1');

    // Certificate Template routes
    Route::get('/certificate-templates', [CertificateTemplateController::class, 'index']);
    Route::post('/certificate-templates', [CertificateTemplateController::class, 'store'])->middleware('licence.limit:certificate_templates');
    Route::get('/certificate-templates/{id}/fields', [CertificateTemplateController::class, 'fields']);
    Route::get('/certificate-templates/{id}', [CertificateTemplateController::class, 'show']);
    Route::put('/certificate-templates/{id}/set-default', [CertificateTemplateController::class, 'setDefault']);
    Route::delete('/certificate-templates/{id}', [CertificateTemplateController::class, 'destroy']);

    // Certificate Generation routes
    Route::post('/activities/{activityId}/certificate-content/{id}/generate', [CertificateController::class, 'generate']);
    Route::get('/activities/{activityId}/certificate/issued', [CertificateController::class, 'getIssuedCertificateForActivity'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::put('/activities/{activityId}/documentation', [DocumentationContentController::class, 'update']);
    Route::delete('/activities/{activityId}/documentation', [DocumentationContentController::class, 'destroy']);

    // Event Content routes
    Route::post('/activities/{activityId}/event', [EventContentController::class, 'store']);
    Route::get('/activities/{activityId}/event', [EventContentController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::put('/activities/{activityId}/event', [EventContentController::class, 'update']);
    Route::delete('/activities/{activityId}/event', [EventContentController::class, 'destroy']);

    // Video Hand-in Content routes
    Route::post('/activities/{activityId}/video-hand-in', [VideoHandInContentController::class, 'store']);
    Route::get('/activities/{activityId}/video-hand-in', [VideoHandInContentController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::put('/activities/{activityId}/video-hand-in', [VideoHandInContentController::class, 'update']);
    Route::delete('/activities/{activityId}/video-hand-in', [VideoHandInContentController::class, 'destroy']);

    // Certificate Content routes
    Route::post('/activities/{activityId}/certificate', [CertificateContentController::class, 'store']);
    Route::get('/activities/{activityId}/certificate', [CertificateContentController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::put('/activities/{activityId}/certificate', [CertificateContentController::class, 'update']);
    Route::delete('/activities/{activityId}/certificate', [CertificateContentController::class, 'destroy']);

    // Feedback Content routes
    Route::post('/activities/{activityId}/feedback', [FeedbackContentController::class, 'store']);
    Route::get('/activities/{activityId}/feedback', [FeedbackContentController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':activity,activityId');
    Route::put('/activities/{activityId}/feedback', [FeedbackContentController::class, 'update']);
    Route::delete('/activities/{activityId}/feedback', [FeedbackContentController::class, 'destroy']);

    // Feedback Submission routes
    Route::get('/feedback/user/submissions', [FeedbackSubmissionController::class, 'getUserSubmissions']);
    Route::get('/feedback/user/{userId}/submissions', [FeedbackSubmissionController::class, 'getUserSubmissionsById']);
    Route::get('/feedback/{feedbackContentId}/submissions', [FeedbackSubmissionController::class, 'index'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':feedback,feedbackContentId');
    Route::post('/feedback/{feedbackContentId}/submissions', [FeedbackSubmissionController::class, 'store'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':feedback,feedbackContentId');
    Route::get('/feedback/submissions/{submissionId}', [FeedbackSubmissionController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':feedback_submission,submissionId');
    Route::put('/feedback/submissions/{submissionId}', [FeedbackSubmissionController::class, 'update'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':feedback_submission,submissionId');
    Route::post('/feedback/submissions/{submissionId}/submit', [FeedbackSubmissionController::class, 'submit'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':feedback_submission,submissionId');
    Route::delete('/feedback/submissions/{submissionId}', [FeedbackSubmissionController::class, 'destroy'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':feedback_submission,submissionId');

    // Course Delivery routes
    // Course routes
    Route::get('/courses', [CourseController::class, 'index']);
    Route::post('/courses', [CourseController::class, 'store']);
    Route::get('/courses/{id}', [CourseController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':course,id');
    Route::put('/courses/{id}', [CourseController::class, 'update']);
    Route::delete('/courses/{id}', [CourseController::class, 'destroy']);
    Route::post('/courses/{id}/publish', [CourseController::class, 'publish'])->middleware('licence.limit:published_courses');
    Route::post('/courses/{id}/archive', [CourseController::class, 'archive']);
    Route::post('/courses/{id}/duplicate', [CourseController::class, 'duplicate']);

    // Course Section routes
    Route::get('/courses/{courseId}/sections', [CourseSectionController::class, 'index'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':course,courseId');
    Route::post('/courses/{courseId}/sections', [CourseSectionController::class, 'store']);
    Route::get('/sections/{id}', [CourseSectionController::class, 'show'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':section,id');
    Route::put('/sections/{id}', [CourseSectionController::class, 'update']);
    Route::delete('/sections/{id}', [CourseSectionController::class, 'destroy']);
    Route::post('/courses/{courseId}/sections/reorder', [CourseSectionController::class, 'reorder']);

    // Enrollment routes
    Route::get('/enrollments', [EnrollmentController::class, 'index'])->middleware('academy.staff');
    Route::post('/enrollments', [EnrollmentController::class, 'store'])->middleware('licence.limit:active_learners')->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':course,input_course');
    Route::get('/enrollments/{id}', [EnrollmentController::class, 'show']);
    Route::put('/enrollments/{id}', [EnrollmentController::class, 'update']);
    Route::delete('/enrollments/{id}', [EnrollmentController::class, 'destroy']);
    Route::get('/my-enrollments', [EnrollmentController::class, 'myEnrollments']);
    Route::get('/courses/{courseId}/enrollments', [EnrollmentController::class, 'courseEnrollments']);

    // Learner routes
    Route::get('/learners/{userId}', [LearnerController::class, 'show'])->middleware('academy.staff');
    Route::get('/learners/{userId}/enrollments/{enrollmentId}/submissions', [LearnerController::class, 'getEnrollmentSubmissions'])->middleware('academy.staff');

    // Learner device slots: the learner reads their own; an instructor manages
    // a learner of their own academy.
    Route::get('/me/devices', [LearnerDeviceController::class, 'mine']);
    Route::get('/learners/{userId}/devices', [LearnerDeviceController::class, 'index']);
    Route::delete('/learners/{userId}/devices/{deviceId}', [LearnerDeviceController::class, 'destroy']);

    // Activity Completion routes
    Route::get('/enrollments/{enrollmentId}/activity-completions', [ActivityCompletionController::class, 'index'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':enrollment,enrollmentId');
    Route::put('/enrollments/{enrollmentId}/activity-completions/{activityId}', [ActivityCompletionController::class, 'update'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':enrollment,enrollmentId');
    Route::get('/enrollments/{enrollmentId}/progress', [ActivityCompletionController::class, 'progress'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':enrollment,enrollmentId');
    Route::post('/enrollments/{enrollmentId}/activity-completions/{activityId}/reset', [ActivityCompletionController::class, 'reset']);
    Route::post('/enrollments/{enrollmentId}/activity-completions/reset-all', [ActivityCompletionController::class, 'resetAll']);

    // E-commerce routes
    // Product Category routes
    Route::get('/product-categories', [ProductCategoryController::class, 'index']);
    Route::post('/product-categories', [ProductCategoryController::class, 'store']);
    Route::get('/product-categories/{id}', [ProductCategoryController::class, 'show']);
    Route::put('/product-categories/{id}', [ProductCategoryController::class, 'update']);
    Route::delete('/product-categories/{id}', [ProductCategoryController::class, 'destroy']);
    Route::get('/product-categories/hierarchy', [ProductCategoryController::class, 'hierarchy']);

    Route::middleware('academy.staff')->group(function () {
        $controller = \App\Http\Controllers\Api\CourseProductPlanController::class;
        Route::get('/products/{productId}/subscription-plans', [$controller,'index'])->whereNumber('productId');
        Route::post('/products/{productId}/subscription-plans', [$controller,'save'])->whereNumber('productId');
        Route::put('/products/{productId}/subscription-plans/{planId}', [$controller,'save'])->whereNumber('productId')->whereNumber('planId');
    });

    // Product routes
    Route::get('/products', [ProductController::class, 'index']);
    Route::post('/products', [ProductController::class, 'store']);
    Route::get('/products/{id}', [ProductController::class, 'show']);
    Route::put('/products/{id}', [ProductController::class, 'update']);
    Route::delete('/products/{id}', [ProductController::class, 'destroy']);
    Route::post('/products/{id}/activate', [ProductController::class, 'activate']);
    Route::post('/products/{id}/deactivate', [ProductController::class, 'deactivate']);
    Route::post('/products/{id}/feature', [ProductController::class, 'feature']);
    Route::post('/products/{id}/unfeature', [ProductController::class, 'unfeature']);

    // Product Asset routes (for instructors to add external links to products)
    Route::get('/products/{product}/assets/upload-url', [ProductAssetController::class, 'getUploadUrl']);
    Route::get('/products/{product}/assets', [ProductAssetController::class, 'index']);
    Route::post('/products/{product}/assets', [ProductAssetController::class, 'store']);
    Route::put('/products/{product}/assets/{asset}', [ProductAssetController::class, 'update']);
    Route::delete('/products/{product}/assets/{asset}', [ProductAssetController::class, 'destroy']);

    // Enrollment Code routes
    Route::post('/enrollment-codes/generate', [EnrollmentCodeController::class, 'generate']);
    Route::get('/enrollment-codes', [EnrollmentCodeController::class, 'index']);
    Route::get('/enrollment-codes/statistics/{productId}', [EnrollmentCodeController::class, 'statistics']);
    Route::post('/enrollment-codes/redeem', [EnrollmentCodeController::class, 'redeem'])->middleware('licence.limit:active_learners');
    Route::post('/enrollment-codes/{id}/deactivate', [EnrollmentCodeController::class, 'deactivate']);
    Route::post('/enrollment-codes/bulk-deactivate', [EnrollmentCodeController::class, 'bulkDeactivate']);
    Route::post('/enrollment-codes/export', [EnrollmentCodeController::class, 'export']);
    Route::get('/enrollment-codes/{id}', [EnrollmentCodeController::class, 'show']);

    // Sales Forms routes (Marketing > Sales Forms builder & admin)
    Route::middleware('academy.staff')->group(function () {
        Route::get('/sales-forms/attachable-products', [SalesFormController::class, 'attachableProducts']);
        Route::get('/sales-forms/course-structure/{courseId}', [SalesFormController::class, 'courseStructure']);
        Route::get('/sales-forms/analytics/summary', [SalesFormController::class, 'analyticsSummary']);
        Route::get('/sales-forms', [SalesFormController::class, 'index']);
        Route::post('/sales-forms', [SalesFormController::class, 'store'])->middleware('licence.feature:sales_forms');
        Route::post('/sales-forms/{form}/campaigns/audience-preview', [SalesFormCampaignAudienceController::class, 'preview'])
            ->middleware('licence.feature:marketing_automations');
        Route::get('/sales-forms/{id}', [SalesFormController::class, 'show']);
        Route::put('/sales-forms/{id}', [SalesFormController::class, 'update'])->middleware('licence.feature:sales_forms');
        Route::delete('/sales-forms/{id}', [SalesFormController::class, 'destroy'])->middleware('licence.feature:sales_forms');
        Route::post('/sales-forms/{id}/publish', [SalesFormController::class, 'publish'])->middleware('licence.feature:sales_forms');
        Route::get('/sales-forms/{id}/analytics', [SalesFormController::class, 'analytics']);
        Route::get('/sales-forms/{id}/analytics/completion', [SalesFormController::class, 'completionAnalytics']);
        Route::get('/sales-forms/{id}/submissions', [SalesFormController::class, 'submissions']);
        Route::get('/sales-forms/{id}/submissions/export', [SalesFormController::class, 'exportSubmissions'])->middleware('licence.feature:data_exports');
        Route::post('/sales-forms/orders/{orderId}/complete', [SalesFormSubmissionController::class, 'completeOrder']);
    });

    // Marketing automations (Email/WhatsApp triggers — /settings/integrations/automations)
    Route::get('/academy-whatsapp', [AcademyWhatsAppController::class, 'show'])->middleware('throttle:30,1');
    Route::post('/academy-whatsapp', [AcademyWhatsAppController::class, 'connect'])->middleware('throttle:6,1');
    Route::get('/academy-whatsapp/qr', [AcademyWhatsAppController::class, 'qr'])->middleware('throttle:30,1');
    Route::post('/academy-whatsapp/pairing-code', [AcademyWhatsAppController::class, 'pairingCode'])->middleware('throttle:5,1,academy-whatsapp-code');
    Route::delete('/academy-whatsapp', [AcademyWhatsAppController::class, 'disconnect'])->middleware('throttle:6,1');
    Route::get('/marketing-automations', [MarketingAutomationController::class, 'index']);
    Route::post('/marketing-automations/{trigger}/generate-copy', [MarketingAutomationController::class, 'generateCopy'])->middleware('licence.feature:marketing_automations');
    Route::put('/marketing-automations/{trigger}', [MarketingAutomationController::class, 'upsert'])->middleware('licence.feature:marketing_automations');

    Route::prefix('measurement-destinations')->middleware('throttle:30,1,measurement-settings')
        ->controller(MeasurementDestinationController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::patch('/{destination}', 'update')->whereNumber('destination');
            Route::post('/{destination}/diagnose', 'diagnose')->whereNumber('destination')->middleware('throttle:8,1,measurement-diagnostics');
            Route::delete('/{destination}', 'destroy')->whereNumber('destination');
        });

    // "Notify me" interest in coming-soon integrations
    Route::get('/integration-interests', [IntegrationInterestController::class, 'index']);
    Route::post('/integration-interests', [IntegrationInterestController::class, 'store']);

    Route::prefix('academy-workflows')->middleware('throttle:60,1')->controller(AcademyWorkflowController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::post('/simulate', 'simulate');
        Route::put('/{workflow}', 'update')->whereNumber('workflow');
        Route::post('/{workflow}/publish', 'publish')->whereNumber('workflow');
        Route::post('/{workflow}/pause', 'pause')->whereNumber('workflow');
        Route::get('/{workflow}/runs', 'runs')->whereNumber('workflow');
    });

    // Order routes
    Route::get('/orders', [OrderController::class, 'index'])->middleware('academy.staff');
    Route::post('/orders', [OrderController::class, 'store']);
    Route::get('/orders/{id}', [OrderController::class, 'show']);
    Route::post('/orders/{orderId}/payment-link', OrderPaymentLinkController::class)
        ->whereNumber('orderId');
    Route::put('/orders/{id}/status', [OrderController::class, 'updateStatus']);
    Route::get('/my-orders', [OrderController::class, 'myOrders']);

    // Digital Product routes (for customers to access purchased digital products)
    Route::get('/digital-products', [DigitalProductController::class, 'index']);
    Route::get('/digital-products/access/{token}', [DigitalProductController::class, 'access']);

    // Plan routes
    Route::get('/plans', [PlanController::class, 'index']);
    Route::get('/plans/{id}', [PlanController::class, 'show']);
    Route::get('/plans/type/{type}', [PlanController::class, 'getByType']);
    Route::post('/plans/compare', [PlanController::class, 'compare']);

    // Authenticated Plan Management
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/plans', [PlanController::class, 'store']);
        Route::put('/plans/{id}', [PlanController::class, 'update']);
        Route::delete('/plans/{id}', [PlanController::class, 'destroy']);
        Route::get('/admin/personalization-requests', [PersonalizationRequestController::class, 'index']);
        Route::put('/admin/personalization-requests/{id}', [PersonalizationRequestController::class, 'update']);
    });

    // Profile routes
    Route::get('/profile', [ProfileController::class, 'getProfile']);
    Route::put('/profile', [ProfileController::class, 'updateProfile']);
    Route::put('/profile/photo', [ProfileController::class, 'updateProfilePhoto']);

    // Payment Gateway routes
    Route::get('/payment-gateways', [PaymentGatewayController::class, 'index']);
    Route::post('/payment-gateways', [PaymentGatewayController::class, 'store'])->middleware('licence.limit:payment_gateways');
    Route::get('/payment-gateways/{id}', [PaymentGatewayController::class, 'show']);
    Route::put('/payment-gateways/{id}', [PaymentGatewayController::class, 'update']);
    Route::delete('/payment-gateways/{id}', [PaymentGatewayController::class, 'destroy']);
    Route::get('/payment-gateway-types', [PaymentGatewayController::class, 'getTypes']);

    // Billing Payment Gateway routes (always uses platform-scoped gateways, environment_id IS NULL)
    Route::get('/billing/payment-gateways', [BillingPaymentGatewayController::class, 'index']);
    Route::get('/billing/payment-gateways/{id}', [BillingPaymentGatewayController::class, 'show']);
    Route::get('/billing/payment-gateway-types', [BillingPaymentGatewayController::class, 'getAvailableTypes']);
    Route::get('/billing/payment-gateway-default', [BillingPaymentGatewayController::class, 'getDefault']);

    // Transaction routes
    Route::get('/transactions', [TransactionController::class, 'index']);
    Route::post('/transactions', [TransactionController::class, 'store']);
    Route::get('/transactions/{id}', [TransactionController::class, 'show']);
    Route::put('/transactions/{id}/status', [TransactionController::class, 'updateStatus']);
    // KURSA Phase 5 (doc §9.9): admin/finance refund flow. Gateway-supported →
    // /refund; unsupported gateways return 409 and are recorded via /refund/manual.
    Route::post('/transactions/{id}/refund', [TransactionController::class, 'refund']);
    Route::post('/transactions/{id}/refund/manual', [TransactionController::class, 'refundManual']);
    // Marketing routes
    // Referral routes
    Route::get('/marketing/referrals', [ReferralEnvironmentController::class, 'index']);
    Route::post('/marketing/referrals', [ReferralEnvironmentController::class, 'store'])->middleware('licence.feature:coupons_referrals,full');
    Route::get('/marketing/referrals/{id}', [ReferralEnvironmentController::class, 'show']);
    Route::put('/marketing/referrals/{id}', [ReferralEnvironmentController::class, 'update'])->middleware('licence.feature:coupons_referrals,full');
    Route::delete('/marketing/referrals/{id}', [ReferralEnvironmentController::class, 'destroy'])->middleware('licence.feature:coupons_referrals,full');
    Route::get('/marketing/my-referrals', [ReferralEnvironmentController::class, 'myReferrals']);
    Route::post('/marketing/referrals/validate', [ReferralEnvironmentController::class, 'validate']);
    Route::get('/marketing/referrals/stats', [ReferralEnvironmentController::class, 'getStats']);

    // Branding routes
    Route::get('/branding', [BrandingController::class, 'index']);
    Route::get('/branding/{id}', [BrandingController::class, 'show'])->where('id', '[0-9]+');
    Route::put('/branding/{id}', [BrandingController::class, 'update'])->where('id', '[0-9]+');
    Route::put('/environments/{id}/branding', [BrandingController::class, 'upsertForEnvironment'])->where('id', '[0-9]+');
    Route::post('/branding/preview', [BrandingController::class, 'preview']);

    // Landing Page Routes
    Route::get('/branding/{id}/landing-page', [BrandingController::class, 'getLandingPageConfig'])->where('id', '[0-9]+');
    Route::put('/branding/{id}/landing-page', [BrandingController::class, 'updateLandingPageConfig'])->where('id', '[0-9]+');
    Route::post('/branding/{id}/landing-page/toggle', [BrandingController::class, 'toggleLandingPage'])->where('id', '[0-9]+');
    Route::get('/products/{id}/landing-page', [ProductLandingPageController::class, 'show'])->where('id', '[0-9]+');
    Route::put('/products/{id}/landing-page', [ProductLandingPageController::class, 'update'])->where('id', '[0-9]+');
    Route::post('/products/{id}/landing-page/toggle', [ProductLandingPageController::class, 'toggle'])->where('id', '[0-9]+');

    // Landing Page Popup Routes
    Route::get('/branding/{brandingId}/popups', [LandingPagePopupController::class, 'index'])->where('brandingId', '[0-9]+');
    Route::post('/branding/{brandingId}/popups', [LandingPagePopupController::class, 'store'])->where('brandingId', '[0-9]+');
    Route::get('/branding/{brandingId}/popups/{popupId}', [LandingPagePopupController::class, 'show'])->where(['brandingId' => '[0-9]+', 'popupId' => '[0-9]+']);
    Route::put('/branding/{brandingId}/popups/{popupId}', [LandingPagePopupController::class, 'update'])->where(['brandingId' => '[0-9]+', 'popupId' => '[0-9]+']);
    Route::delete('/branding/{brandingId}/popups/{popupId}', [LandingPagePopupController::class, 'destroy'])->where(['brandingId' => '[0-9]+', 'popupId' => '[0-9]+']);
    Route::post('/branding/{brandingId}/popups/{popupId}/toggle', [LandingPagePopupController::class, 'toggle'])->where(['brandingId' => '[0-9]+', 'popupId' => '[0-9]+']);

    Route::get('/social-auth/settings', [SocialAuthSettingsController::class, 'index']);
    Route::put('/social-auth/settings/signup', [SocialAuthSettingsController::class, 'updateSignup']);
    Route::put('/social-auth/providers/{provider}', [SocialAuthSettingsController::class, 'updateProvider'])
        ->where('provider', 'google|facebook|linkedin');

    // SSO provider configuration (per-environment OIDC sign-in)
    Route::get('/sso-providers', [SsoProviderController::class, 'index']);
    Route::post('/sso-providers', [SsoProviderController::class, 'store']);
    Route::put('/sso-providers/{ssoProvider}', [SsoProviderController::class, 'update'])->where('ssoProvider', '[0-9]+');
    Route::delete('/sso-providers/{ssoProvider}', [SsoProviderController::class, 'destroy'])->where('ssoProvider', '[0-9]+');

    // Legal Pages Routes (About Us, Privacy Policy, Legal Notice, Terms of Service)
    Route::get('/legal-pages', [LegalPageController::class, 'index']);
    Route::get('/legal-pages/type/{pageType}', [LegalPageController::class, 'showByType']);
    Route::get('/legal-pages/{id}', [LegalPageController::class, 'show'])->where('id', '[0-9]+');
    Route::post('/legal-pages', [LegalPageController::class, 'store']);
    Route::put('/legal-pages/{id}', [LegalPageController::class, 'update'])->where('id', '[0-9]+');
    Route::post('/legal-pages/{id}/publish', [LegalPageController::class, 'publish'])->where('id', '[0-9]+');
    Route::post('/legal-pages/{id}/unpublish', [LegalPageController::class, 'unpublish'])->where('id', '[0-9]+');
    Route::delete('/legal-pages/{id}', [LegalPageController::class, 'destroy'])->where('id', '[0-9]+');

    // Finance routes — full-commerce finance is a Creator+ feature (doc §4.4).
    // Free (financial_reports=basic) is blocked from these full endpoints.
    Route::middleware(['academy.staff', 'licence.feature:financial_reports,full'])->group(function () {
        Route::get('/finance/overview', [FinanceController::class, 'overview']);
        Route::get('/finance/subscription', [FinanceController::class, 'subscription']);
        Route::get('/finance/orders', [FinanceController::class, 'orders']);
        Route::get('/finance/transactions', [FinanceController::class, 'transactions']);
        Route::get('/finance/revenue-by-product-type', [FinanceController::class, 'revenueByProductType']);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/subscription/{id}', [SubscriptionController::class, 'show']);
        Route::get('/subscription/{id}/payments', [SubscriptionController::class, 'payments']);
        Route::post('/subscription/{id}/retry-payment', [SubscriptionController::class, 'retryPayment']);
        Route::post('/subscription/{id}/cancel', [SubscriptionController::class, 'cancel']);
        Route::put('/subscription/{id}', [SubscriptionController::class, 'update']);
        Route::post('/subscription/upgrade', [SubscriptionController::class, 'upgrade']);

        // Advanced subscription management endpoints
        Route::get('/subscriptions', [SubscriptionController::class, 'index']);
        Route::post('/subscriptions', [SubscriptionController::class, 'store']);
        Route::get('/subscriptions/{id}', [SubscriptionController::class, 'adminShow']);
        Route::put('/subscriptions/{id}', [SubscriptionController::class, 'adminUpdate']);
        Route::delete('/subscriptions/{id}', [SubscriptionController::class, 'destroy']);
        Route::post('/subscriptions/{id}/suspend', [SubscriptionController::class, 'suspend']);
        Route::post('/subscriptions/{id}/reactivate', [SubscriptionController::class, 'reactivate']);

        // Customer management endpoints for admin
        Route::get('/customers', [CustomerController::class, 'index']);
        Route::post('/customers', [CustomerController::class, 'store']);
        Route::get('/customers/{id}', [CustomerController::class, 'show']);
        Route::put('/customers/{id}', [CustomerController::class, 'update']);
        Route::delete('/customers/{id}', [CustomerController::class, 'destroy']);

        // Admin subscription management endpoints
        Route::post('/subscription/{id}/calculate-proration', [SubscriptionController::class, 'calculateProration']);
        Route::post('/subscription/{id}/change-plan', [SubscriptionController::class, 'changePlan']);
        Route::get('/subscription/{id}/failed-payment', [SubscriptionController::class, 'getFailedPayment']);
        Route::post('/subscription/{id}/renew', [SubscriptionController::class, 'renew']);
        Route::post('/subscription/{id}/cancel-subscription', [SubscriptionController::class, 'cancelSubscription']);
        Route::post('/platform-payments', [PlatformPaymentController::class, 'store']);

        // Admin subscription management endpoints
        Route::get('/subscriptions', [SubscriptionController::class, 'index']);
        Route::post('/subscriptions', [SubscriptionController::class, 'store']);
        Route::get('/subscriptions/{id}', [SubscriptionController::class, 'adminShow']);
        Route::put('/subscriptions/{id}', [SubscriptionController::class, 'adminUpdate']);
        Route::delete('/subscriptions/{id}', [SubscriptionController::class, 'destroy']);
        Route::post('/subscriptions/{id}/suspend', [SubscriptionController::class, 'suspend']);
        Route::post('/subscriptions/{id}/reactivate', [SubscriptionController::class, 'reactivate']);

        // Admin Invoice Management
        Route::post('/admin/invoices/regenerate', [App\Http\Controllers\Api\Admin\InvoiceController::class, 'regenerate']);
    });

    // Analytics routes
    Route::get('/analytics/overview', [AnalyticsController::class, 'overview'])->middleware('academy.staff');
    Route::get('/analytics/user-engagement', [AnalyticsController::class, 'userEngagement'])->middleware('academy.staff');
    Route::get('/analytics/course-analytics', [AnalyticsController::class, 'courseAnalytics'])->middleware('academy.staff');
    Route::get('/analytics/certificate-analytics', [AnalyticsController::class, 'certificateAnalytics'])->middleware('academy.staff');

    // Unified environment-scoped analytics (audience, learning, commerce,
    // subscriptions, payouts, engagement, traffic) — EnvironmentAnalyticsService.
    Route::get('/analytics/environment/overview', [EnvironmentAnalyticsController::class, 'overview'])->middleware('academy.staff');

    // Analytics widgets (financial + traffic)
    Route::get('/analytics/financial-widgets', [AnalyticsWidgetsController::class, 'financialWidgets'])->middleware('academy.staff');
    Route::get('/analytics/traffic-widgets', [AnalyticsWidgetsController::class, 'trafficWidgets'])->middleware('academy.staff');

    // File routes
    Route::post('/files', [FileController::class, 'store']);
    Route::post('/files/batch', [FileController::class, 'batchStore']); // New batch route
    Route::get('/environments/{environmentId}/files', [FileController::class, 'getByEnvironment']);

    // Media Asset routes
    Route::get('/media', [MediaAssetController::class, 'index']); // Listing
    Route::post('/media/upload/init', [MediaAssetController::class, 'initUpload']);
    Route::post('/media/upload/{id}/complete', [MediaAssetController::class, 'completeUpload']);
    // Resumable direct-to-MinIO multipart upload (init + complete relay; sign/parts go browser->media-service)
    Route::post('/media/upload/multipart/init', [MediaAssetController::class, 'initMultipartUpload']);
    Route::post('/media/upload/multipart/{id}/complete', [MediaAssetController::class, 'completeMultipartUpload']);
    Route::post('/media/upload/multipart/{id}/abort', [MediaAssetController::class, 'abortMultipartUpload']);
    Route::get('/media/playback/{id}', [MediaAssetController::class, 'playbackSession']);
    Route::post('/media/{id}/download', [MediaAssetController::class, 'download'])->middleware('throttle:30,1');
    Route::get('/media/{id}', [MediaAssetController::class, 'show']);
    Route::delete('/media/{id}', [MediaAssetController::class, 'destroy']); // Deletion

    Route::get('/notifications/academy-activity', AcademyActivityController::class)
        ->middleware(['academy.staff', 'throttle:60,1']);

    // User Notification routes
    Route::get('/environments/{environmentId}/notifications', [UserNotificationController::class, 'index']);
    Route::get('/environments/{environmentId}/notifications/unread-count', [UserNotificationController::class, 'unreadCount']);
    Route::put('/environments/{environmentId}/notifications/{notificationId}/read', [UserNotificationController::class, 'markAsRead']);
    Route::put('/environments/{environmentId}/notifications/read-all', [UserNotificationController::class, 'markAllAsRead']);
    // Test broadcast route (auth required): expects environment_id, optional user_id, type, title, message, data
    Route::post('/notifications/test-broadcast', [UserNotificationController::class, 'testBroadcast']);

    // Web Push (Native) routes
    Route::get('/push/vapid-public-key', [PushSubscriptionController::class, 'vapidPublicKey']);
    Route::post('/environments/{environmentId}/push-subscriptions', [PushSubscriptionController::class, 'store']);
    Route::delete('/environments/{environmentId}/push-subscriptions', [PushSubscriptionController::class, 'destroy']);
    Route::get('/files/{id}', [FileController::class, 'show']);
    Route::put('/files/{id}', [FileController::class, 'update']);
    Route::delete('/files/{id}', [FileController::class, 'destroy']);
});

// Webhook routes (Signature verified, no auth:sanctum)
Route::post('/webhooks/media/processing', [MediaAssetController::class, 'processingWebhook']);
// Bunny Stream encoding webhook (protected by shared secret, no auth:sanctum)
Route::post('/webhooks/bunny/stream', [MediaAssetController::class, 'bunnyWebhook']);

// Note: Public routes (/branding/public, /environment/status, /subscription/current)
// are defined in routes/api-public.php to bypass Sanctum's EnsureFrontendRequestsAreStateful middleware

// Validation routes
Route::post('/subdomains/validate', [ValidationController::class, 'validateSubdomain']);
Route::post('/domains/validate', [ValidationController::class, 'validateDomain'])->middleware('licence.feature:custom_domain');
Route::post('/emails/validate', [ValidationController::class, 'validateEmail']);

// Enrollment code public route - allows unauthenticated users to redeem codes with account creation
Route::post('/enrollment-codes/redeem-with-registration', [EnrollmentCodeController::class, 'redeemWithRegistration'])->middleware('licence.limit:active_learners');

// Certificate public routes
Route::get('/certificates/download/{path}', [CertificateController::class, 'download'])->name('api.certificates.download');
Route::get('/certificates/preview/{path}', [CertificateController::class, 'preview'])->name('api.certificates.preview');

// Certificate routes
Route::post('/certificates/verify', [CertificateController::class, 'verify']);
Route::post('/certificate-content/{certificateContentId}/issue', [CertificateController::class, 'issueCertificate'])->middleware(['auth:sanctum', 'environment.required'])->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':certificate,certificateContentId');
Route::get('/user/certificates', [CertificateController::class, 'getUserCertificates'])->middleware(['auth:sanctum', 'environment.required']);

Route::group(['prefix' => 'storefront'], function () {
    Route::get('/{environmentId}/products/{productId}/subscription-plans', [\App\Http\Controllers\Api\CourseProductPlanController::class,'catalog'])->whereNumber('environmentId')->whereNumber('productId');
    // Public storefront routes that don't require authentication
    Route::get('/{environmentId}/products', [StorefrontController::class, 'getProducts']);
    Route::get('/{environmentId}/products/{productId}', [StorefrontController::class, 'getProduct']);

    // Get Course By Slug
    Route::get('/{environmentId}/courses/{slug}', [StorefrontController::class, 'getCourseBySlug']);

    // Get featured products
    Route::get('/{environmentId}/featured-products', [StorefrontController::class, 'getFeaturedProducts']);

    // Additional routes for singular product access (for backward compatibility)
    Route::get('/{environmentId}/product/{productId}', [StorefrontController::class, 'getProduct']);

    // Get product categories
    Route::get('/{environmentId}/categories', [StorefrontController::class, 'getCategories']);
    Route::get('/{environmentId}/categories/{categoryId}', [StorefrontController::class, 'getCategory']);

    // Get payment methods
    Route::get('/{environmentId}/payment-methods', [StorefrontController::class, 'getPaymentMethods']);

    // Get payment gateways
    Route::get('/{environmentId}/payment-gateways', [StorefrontController::class, 'getPaymentGateways']);

    // Process checkout
    Route::post('/{environmentId}/checkout', [StorefrontController::class, 'checkout']);

    // Get Order
    Route::get('/{environmentId}/orders/{orderId}', [StorefrontController::class, 'getOrder']);

    // Get all approved product reviews for the entire store
    Route::get('/{environmentId}/reviews', [StorefrontController::class, 'getStoreReviews']);

    // Get product reviews
    Route::get('/{environmentId}/products/{productId}/reviews', [StorefrontController::class, 'getProductReviews']);

    // Submit product review
    Route::post('/{environmentId}/products/{productId}/reviews', [StorefrontController::class, 'submitProductReview']);

    // Get countries, states, cities
    Route::get('/{environmentId}/countries', [StorefrontController::class, 'getCountries']);
    Route::get('/{environmentId}/states/{country}', [StorefrontController::class, 'getStates']);
    Route::get('/{environmentId}/cities/{country}/{state}', [StorefrontController::class, 'getCities']);

    // Get tax rate for location
    Route::post('/{environmentId}/tax-rate', [StorefrontController::class, 'getTaxRateForLocation']);

    // Calculate product price with commission (for product creation)
    Route::post('/{environmentId}/calculate-product-price', [StorefrontController::class, 'calculateProductPriceWithCommission']);

    // Free course enrollment (requires authentication)
    Route::post('/{environmentId}/enroll-free', [StorefrontController::class, 'enrollFree'])->middleware('licence.limit:active_learners');
});

// Continue payment for a pending order
Route::post('/storefront/orders/{orderId}/continue-payment', [StorefrontController::class, 'continuePayment'])->middleware(['auth:sanctum', 'environment.required']);

Route::middleware(['auth:sanctum', 'environment.required'])->group(function () {
    Route::get('/subscription-products/subscriptions', [SubscriptionProductController::class, 'index']);
    Route::get('/subscription-products/subscriptions/{subscriptionId}', [SubscriptionProductController::class, 'show']);
    Route::get('/subscription-products/users/{userId}/subscriptions', [SubscriptionProductController::class, 'userSubscriptions']);
    Route::post('/subscription-products/{environmentId}/subscribe', [SubscriptionProductController::class, 'subscribe']);
    Route::post('/subscription-products/orders/{orderId}/continue-payment', [SubscriptionProductController::class, 'continuePayment']);
    Route::post('/subscription-products/subscriptions/{subscriptionId}/renew', [SubscriptionProductController::class, 'renew']);
    Route::post('/subscription-products/subscriptions/{subscriptionId}/cancel', [SubscriptionProductController::class, 'cancel']);
    Route::post('/subscription-products/subscriptions/{subscriptionId}/pause', [SubscriptionProductController::class, 'pause']);
    Route::post('/subscription-products/subscriptions/{subscriptionId}/resume', [SubscriptionProductController::class, 'resume']);
});

// Payment Routes
Route::post('/webhooks/flutterwave/{environment}', \App\Http\Controllers\Api\FlutterwaveWebhookController::class)
    ->whereNumber('environment')->middleware('throttle:120,1');
Route::post('/payments/paystack/sandbox/{transaction}/start', [\App\Http\Controllers\Api\PaystackNigeriaController::class, 'start'])
    ->whereNumber('transaction')->middleware(['auth:sanctum', 'environment.required', 'throttle:20,1']);
Route::group(['prefix' => 'payments'], function () {
    Route::match(['get', 'post'], '/transactions/callback/success/{environment_id}', [TransactionController::class, 'callbackSuccess'])->name('api.transactions.callback.success');
    Route::match(['get', 'post'], '/transactions/callback/failure/{environment_id}', [TransactionController::class, 'callbackFailure'])->name('api.transactions.callback.failure');
    Route::match(['get', 'post'], '/transactions/webhook/{gateway}/{environment_id}', [TransactionController::class, 'webhook'])->name('api.transactions.webhook');
    Route::get('/paypal/return', [TransactionController::class, 'paypalReturn'])->name('api.paypal.return');
    Route::get('/paypal/cancel', [TransactionController::class, 'paypalCancel'])->name('api.paypal.cancel');

    // Public payment-status poll endpoint (KURSA plan §9.2). Display-only:
    // browser checkouts poll this to observe asynchronous settlement.
    Route::get('/transactions/{transaction_uuid}/status', [TransactionController::class, 'pollStatus'])
        ->middleware('throttle:60,1')
        ->name('api.transactions.status');
});

// Team Management Routes
Route::middleware(['auth:sanctum', 'environment.required'])->group(function () {
    // Team routes
    Route::get('/teams', [TeamController::class, 'index']);
    Route::post('/teams', [TeamController::class, 'store']);
    Route::get('/teams/{id}', [TeamController::class, 'show']);
    Route::put('/teams/{id}', [TeamController::class, 'update']);
    Route::delete('/teams/{id}', [TeamController::class, 'destroy']);

    // Team members routes
    Route::get('/teams/{id}/members', [TeamController::class, 'getTeamMembers']);
    Route::post('/teams/invite', [TeamController::class, 'inviteMember'])->middleware('licence.limit:admin_seats');
    Route::post('/teams/accept-invitation', [TeamController::class, 'acceptInvitation']);
    Route::post('/teams/remove-member', [TeamController::class, 'removeMember']);
    Route::post('/teams/update-member-role', [TeamController::class, 'updateMemberRole']);
});

// Include the environment authentication routes
require __DIR__.'/environment-auth.php';

// Include the learner routes
require __DIR__.'/learner.php';

// Enrollment Analytics Routes
Route::middleware(['auth:sanctum', 'environment.required'])->prefix('analytics')->group(function () {
    // Track activity analytics
    Route::post('/activity/track', [EnrollmentAnalyticsController::class, 'trackActivityAnalytics']);

    // Get analytics for specific activity
    Route::get('/enrollments/{enrollmentId}/activities/{activityId}', [EnrollmentAnalyticsController::class, 'getActivityAnalytics']);

    // Get all analytics for an enrollment
    Route::get('/enrollments/{enrollmentId}', [EnrollmentAnalyticsController::class, 'getEnrollmentAnalytics']);

    // Get analytics summary for a user
    Route::get('/users/{userId}/summary', [EnrollmentAnalyticsController::class, 'getUserAnalyticsSummary']);

    // Get course engagement over time
    Route::get('/courses/{courseId}/engagement-over-time', [EnrollmentAnalyticsController::class, 'getCourseEngagementOverTime']);

    // Get activity engagement leaderboard
    Route::get('/courses/{courseId}/activity-leaderboard', [EnrollmentAnalyticsController::class, 'getActivityEngagementLeaderboard']);
});

// Lesson Discussion Routes
Route::prefix('lessons/{lessonId}/discussions')
    ->controller(LessonDiscussionController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::post('{discussionId}/reply', 'reply');
        Route::delete('{discussionId}', 'destroy');
    })->middleware(['auth:sanctum', 'environment.required']);

// Chat System Routes
Route::middleware(['auth:sanctum', 'environment.required'])->prefix('chat')->group(function () {
    // Discussion routes
    Route::post('discussions', [DiscussionController::class, 'store']);
    Route::get('discussions/{discussion}', [DiscussionController::class, 'show']);
    Route::post('discussions/{discussion}/join', [DiscussionController::class, 'join'])
        ->middleware('throttle:10,1'); // 10 join/leave actions per minute
    Route::post('discussions/{discussion}/leave', [DiscussionController::class, 'leave'])
        ->middleware('throttle:10,1'); // 10 join/leave actions per minute
    Route::get('discussions/{discussion}/participants', [DiscussionController::class, 'participants']);

    // Course-specific discussion routes
    Route::get('courses/{courseId}/discussions', [DiscussionController::class, 'courseDiscussions']);
    Route::post('courses/{courseId}/discussions/get-or-create', [DiscussionController::class, 'getOrCreate']);

    // Message routes with rate limiting
    Route::post('messages', [MessageController::class, 'store'])
        ->middleware('chat.rate.messages'); // 60 messages per minute
    Route::post('discussions/{discussion}/mark-read', [MessageController::class, 'markAsRead']);
});

// Chat Analytics Routes
Route::middleware(['auth:sanctum', 'environment.required'])->prefix('chat/analytics')->group(function () {
    // Course engagement reports
    Route::get('course/{courseId}/engagement', [ChatAnalyticsController::class, 'getCourseEngagementReport']);

    // Participation metrics
    Route::get('course/{courseId}/participation', [ChatAnalyticsController::class, 'getParticipationMetrics']);

    // Certificate eligibility
    Route::get('course/{courseId}/certificate-eligibility', [ChatAnalyticsController::class, 'getCertificateEligibility']);

    // Generate participation certificate
    Route::post('course/{courseId}/users/{userId}/certificate', [ChatAnalyticsController::class, 'generateParticipationCertificate']);

    // Process participation data (webhook endpoint)
    Route::post('participation/process', [ChatAnalyticsController::class, 'processParticipationData']);

    // Dashboard summary
    Route::get('course/{courseId}/dashboard', [ChatAnalyticsController::class, 'getDashboardSummary']);
});

// Chat Archival Routes
// auth:sanctum comes from ChatArchivalController::middleware(); it is repeated
// here so the guard runs after authentication rather than before it.
Route::middleware(['auth:sanctum', 'environment.required'])->prefix('chat/archival')->group(function () {
    // Get archival status for a course
    Route::get('courses/{courseId}/status', [ChatArchivalController::class, 'getArchivalStatus']);

    // Trigger manual archival for a course
    Route::post('courses/{courseId}/archive', [ChatArchivalController::class, 'triggerArchival']);

    // Restore archived messages for a date range
    Route::post('courses/{courseId}/restore', [ChatArchivalController::class, 'restoreMessages']);

    // Get archival statistics
    Route::get('statistics', [ChatArchivalController::class, 'getArchivalStatistics']);

    // Cancel a running archival job
    Route::delete('jobs/{jobId}/cancel', [ChatArchivalController::class, 'cancelArchivalJob']);
});

// Chat Search Routes
// auth:sanctum comes from ChatSearchController::middleware(); see above.
Route::middleware(['auth:sanctum', 'environment.required'])->prefix('chat/search')->group(function () {
    // Search chat messages
    Route::get('messages', [ChatSearchController::class, 'searchMessages']);

    // Get search suggestions
    Route::get('suggestions', [ChatSearchController::class, 'getSearchSuggestions']);

    // Build search index for a course (admin only)
    Route::post('courses/{courseId}/build-index', [ChatSearchController::class, 'buildSearchIndex'])
        ->middleware('can:admin-access,course');

    // Rebuild search index for a course (admin only)
    Route::post('courses/{courseId}/rebuild-index', [ChatSearchController::class, 'rebuildSearchIndex'])
        ->middleware('can:admin-access,course');

    // Get search analytics
    Route::get('analytics', [ChatSearchController::class, 'getSearchAnalytics']);

    // Get search index status
    Route::get('index/status', [ChatSearchController::class, 'getIndexStatus']);
});

// Chat Instructor Routes
// auth:sanctum comes from DiscussionController::middleware(); see above.
Route::middleware(['auth:sanctum', 'environment.required', 'academy.staff'])->prefix('chat/instructor')->group(function () {
    // Get all discussions for instructor (across all their courses)
    Route::get('discussions', [DiscussionController::class, 'instructorDiscussions']);

    // Get discussions for a specific course
    Route::get('courses/{courseId}/discussions', [DiscussionController::class, 'courseDiscussions']);

    // Get discussion analytics for instructor
    Route::get('discussions/analytics', [DiscussionController::class, 'instructorAnalytics']);
});

// Third Party Service Management Routes
Route::middleware(['auth:sanctum', 'environment.required'])->prefix('third-party-services')->group(function () {
    // CRUD operations
    Route::get('/', [ThirdPartyServiceController::class, 'index']);
    Route::post('/', [ThirdPartyServiceController::class, 'store']);
    Route::get('/{id}', [ThirdPartyServiceController::class, 'show']);
    Route::put('/{id}', [ThirdPartyServiceController::class, 'update']);
    Route::delete('/{id}', [ThirdPartyServiceController::class, 'destroy']);

    // Service-specific actions
    Route::post('/{id}/refresh-token', [ThirdPartyServiceController::class, 'refreshToken']);
    Route::post('/{id}/test-connection', [ThirdPartyServiceController::class, 'testConnection']);

    // Utility endpoints
    Route::get('/types/available', [ThirdPartyServiceController::class, 'getServiceTypes']);
});

// Admin API Endpoints for Payment Gateway Centralization
Route::middleware(['auth:sanctum'])->prefix('admin')->group(function () {
    Route::get('/tara-payout-destinations', [TaraPayoutController::class, 'destinations']);
    Route::post('/tara-payout-destinations', [TaraPayoutController::class, 'storeDestination'])->middleware('throttle:30,1');
    Route::post('/tara-payouts', [TaraPayoutController::class, 'store'])->middleware('throttle:10,1');

    // Commission Management
    Route::prefix('commissions')->group(function () {
        Route::get('/', [CommissionController::class, 'index']);
        Route::get('/stats', [CommissionController::class, 'stats']);
        Route::get('/environment/{environmentId}', [CommissionController::class, 'byEnvironment']);
        Route::get('/{id}', [CommissionController::class, 'show']);
        Route::post('/{id}/approve', [CommissionController::class, 'approve']);
        Route::post('/bulk-approve', [CommissionController::class, 'bulkApprove']);
    });

    // Withdrawal Request Management
    Route::prefix('withdrawal-requests')->group(function () {
        Route::get('/', [WithdrawalRequestController::class, 'index']);
        Route::get('/stats', [WithdrawalRequestController::class, 'stats']);
        Route::get('/{id}', [WithdrawalRequestController::class, 'show']);
        Route::post('/{id}/approve', [WithdrawalRequestController::class, 'approve']);
        Route::post('/{id}/reject', [WithdrawalRequestController::class, 'reject']);
        Route::post('/{id}/process', [WithdrawalRequestController::class, 'process']);
    });

    // Centralized Transaction Management
    Route::prefix('centralized-transactions')->group(function () {
        Route::get('/', [CentralizedTransactionController::class, 'index']);
        Route::get('/stats', [CentralizedTransactionController::class, 'stats']);
        Route::get('/export', [CentralizedTransactionController::class, 'export']);
        Route::get('/environment/{environmentId}', [CentralizedTransactionController::class, 'byEnvironment']);
        Route::get('/{id}', [CentralizedTransactionController::class, 'show']);
        Route::put('/{id}', [CentralizedTransactionController::class, 'update']);
    });

    Route::get('/whatsapp/waha', [WahaSessionController::class, 'show'])->middleware('throttle:30,1');
    Route::post('/whatsapp/waha', [WahaSessionController::class, 'create'])->middleware('throttle:5,1');
    Route::get('/whatsapp/waha/qr', [WahaSessionController::class, 'qr'])->middleware('throttle:30,1');
    Route::post('/whatsapp/waha/restart', [WahaSessionController::class, 'restart'])->middleware('throttle:5,1');

    // Owner password-set link re-send. Onboarding emails the link once from an
    // unrelated sender domain, so it is frequently never seen; the stored token
    // is bcrypt-hashed and therefore unrecoverable. This issues a fresh one.
    Route::post('/environments/{environmentId}/resend-password-link', [PasswordLinkController::class, 'resend'])
        ->middleware('throttle:20,1');

    // Operator override for domain liveness (the hourly probe only ever sets it).
    Route::put('/environments/{environmentId}/domain-verification', [DomainVerificationController::class, 'update']);

    // System Dashboard
    Route::prefix('system-dashboard')->group(function () {
        Route::get('/overview', [SystemDashboardController::class, 'overview']);
        Route::get('/environments', [SystemDashboardController::class, 'environments']);
        Route::get('/enrollment-trends', [SystemDashboardController::class, 'enrollmentTrends']);
        Route::get('/revenue-trends', [SystemDashboardController::class, 'revenueTrends']);
        Route::get('/environment-growth', [SystemDashboardController::class, 'environmentGrowth']);
        Route::get('/environments-by-country', [SystemDashboardController::class, 'environmentsByCountry']);
        Route::get('/top-environments', [SystemDashboardController::class, 'topEnvironments']);
        Route::get('/recent-activity', [SystemDashboardController::class, 'recentActivity']);
    });

    // Admin Orders Management
    Route::prefix('orders')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\Admin\OrderController::class, 'index']);
        Route::get('/stats', [App\Http\Controllers\Api\Admin\OrderController::class, 'stats']);
        Route::get('/{id}', [App\Http\Controllers\Api\Admin\OrderController::class, 'show']);
        Route::put('/{id}', [App\Http\Controllers\Api\Admin\OrderController::class, 'update']);
        Route::delete('/{id}', [App\Http\Controllers\Api\Admin\OrderController::class, 'destroy']);
    });

    // Audit Logs
    Route::get('/audit-logs', [AuditLogController::class, 'index']);
    Route::get('/audit-logs/{id}', [AuditLogController::class, 'show']);

    // Environment Payment Configuration
    // Which environment provides the gateways that centralized tenants use.
    // Declared before the /{environmentId} routes so "provider" is not captured
    // as an environment id.
    Route::prefix('centralized-payment-provider')->group(function () {
        Route::get('/', [EnvironmentPaymentConfigController::class, 'showCentralizedProvider']);
        Route::put('/', [EnvironmentPaymentConfigController::class, 'setCentralizedProvider']);
    });

    Route::prefix('environment-payment-configs')->group(function () {
        Route::get('/', [EnvironmentPaymentConfigController::class, 'index']);
        Route::get('/{environmentId}', [EnvironmentPaymentConfigController::class, 'show']);
        Route::put('/{environmentId}', [EnvironmentPaymentConfigController::class, 'update']);
        Route::post('/{environmentId}/toggle', [EnvironmentPaymentConfigController::class, 'toggle']);
    });
});

// Instructor API Endpoints for Earnings and Withdrawals
Route::middleware(['auth:sanctum', 'environment.required', 'academy.staff'])->prefix('instructor')->group(function () {
    Route::get('/domain-attachments', [\App\Http\Controllers\Api\InstructorDomainAttachmentsController::class, 'index']);
    Route::post('/domain-attachments', [\App\Http\Controllers\Api\InstructorDomainAttachmentsController::class, 'store'])->middleware('throttle:12,1');
    Route::get('/domains', \App\Http\Controllers\Api\InstructorDomainsController::class);

    // Earnings Management
    Route::prefix('earnings')->group(function () {
        Route::get('/', [EarningsController::class, 'index']);
        Route::get('/stats', [EarningsController::class, 'stats']);
        Route::get('/balance', [EarningsController::class, 'balance']);
    });

    // Withdrawal Management
    Route::prefix('withdrawals')->group(function () {
        Route::get('/', [WithdrawalController::class, 'index']);
        Route::post('/', [WithdrawalController::class, 'store']);
        Route::get('/{id}', [WithdrawalController::class, 'show']);
    });

    // Payment Configuration
    Route::prefix('payment-config')->group(function () {
        Route::get('/', [PaymentConfigController::class, 'show']);
        Route::put('/', [PaymentConfigController::class, 'update']);

        // Centralized payment gateway opt-in
        Route::get('/centralized', [PaymentConfigController::class, 'getCentralizedConfig']);
        Route::post('/centralized/toggle', [PaymentConfigController::class, 'toggleCentralized']);
    });

    // KURSA Assistant (conversational RAG agent — see InstructorAssistantAgent)
    Route::prefix('assistant')->group(function () {
        Route::post('/message', [InstructorAssistantController::class, 'message'])
            ->middleware('throttle:20,1');
    });

    // AI Course Builder (queued draft generation — see CourseBuilderAgent / GenerateCourseDraftJob)
    Route::prefix('course-builder')->group(function () {
        Route::post('/generate', [CourseBuilderController::class, 'generate'])
            ->middleware('throttle:10,1');
        Route::get('/result/{jobId}', [CourseBuilderController::class, 'result']);
    });
});

// Live Sessions Routes
Route::middleware(['auth:sanctum', 'environment.required'])->prefix('live-sessions')->group(function () {
    Route::get('/', [LiveSessionController::class, 'index']);
    Route::post('/', [LiveSessionController::class, 'store'])->middleware('licence.feature:live_sessions,full');
    Route::get('/stats', [LiveSessionController::class, 'stats']);
    Route::get('/{liveSession}', [LiveSessionController::class, 'show']);
    Route::put('/{liveSession}', [LiveSessionController::class, 'update']);
    Route::delete('/{liveSession}', [LiveSessionController::class, 'destroy']);
    Route::post('/{liveSession}/start', [LiveSessionController::class, 'start']);
    Route::post('/{liveSession}/end', [LiveSessionController::class, 'end']);
    Route::post('/{liveSession}/token', [LiveSessionTokenController::class, 'generateToken']);
});

// LiveKit Webhook (no auth - uses signature verification)
Route::post('/webhooks/livekit', [LiveKitWebhookController::class, 'handle']);

// Live Settings Routes
Route::middleware(['auth:sanctum', 'environment.required'])->prefix('live-settings')->group(function () {
    Route::get('/', [EnvironmentLiveSettingsController::class, 'show']);
    Route::put('/', [EnvironmentLiveSettingsController::class, 'update']);
    Route::get('/usage', [EnvironmentLiveSettingsController::class, 'usage']);
});
