<?php

namespace Tests\Feature;

use App\Events\MetaSalesFormCompleted;
use App\Events\OrderCompleted;
use App\Events\OrderPlaced;
use App\Listeners\ProcessOrderItems;
use App\Mail\WelcomeToEnvironment;
use App\Models\AssetDelivery;
use App\Models\Block;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Environment;
use App\Models\MarketingConsent;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAsset;
use App\Models\SalesForm;
use App\Models\SalesFormField;
use App\Models\SalesFormSubmission;
use App\Models\Template;
use App\Models\User;
use App\Services\MetaConversionsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SalesFormWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $trainer;

    private Environment $environment;

    private Product $product;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trainer = User::factory()->create(['role' => 'company_teacher']);

        $this->environment = Environment::create([
            'name' => 'Test Environment',
            'primary_domain' => 'test.example.com',
            'slug' => 'test-env',
            'is_active' => true,
            'owner_id' => $this->trainer->id,
        ]);
        session(['current_environment_id' => $this->environment->id]);

        $template = Template::create([
            'title' => 'Sample Template',
            'environment_id' => $this->environment->id,
            'created_by' => $this->trainer->id,
        ]);

        $this->course = Course::create([
            'title' => 'Sample Course',
            'environment_id' => $this->environment->id,
            'created_by' => $this->trainer->id,
            'template_id' => $template->id,
        ]);

        $this->product = Product::create([
            'name' => 'Sample Product',
            'slug' => 'sample-product',
            'price' => 50,
            'currency' => 'USD',
            'status' => 'active',
            'environment_id' => $this->environment->id,
            'created_by' => $this->trainer->id,
        ]);
        $this->product->courses()->attach($this->course->id);
    }

    private function makePublishedForm(): SalesForm
    {
        $form = SalesForm::create([
            'environment_id' => $this->environment->id,
            'created_by' => $this->trainer->id,
            'title' => 'Lead Form',
            'slug' => 'lead-form',
            'status' => SalesForm::STATUS_PUBLISHED,
        ]);
        $form->products()->attach($this->product->id);
        SalesFormField::create([
            'sales_form_id' => $form->id,
            'type' => 'short_text',
            'field_key' => 'city',
            'label' => 'City',
            'is_required' => false,
            'order' => 0,
        ]);

        return $form;
    }

    /** @test */
    public function public_form_lists_the_courses_and_blocks_in_each_product(): void
    {
        $form = $this->makePublishedForm();
        Block::create([
            'title' => 'First steps',
            'order' => 1,
            'template_id' => $this->course->template_id,
            'created_by' => $this->trainer->id,
        ]);

        $this->getJson("/api/sales-forms/public/{$form->slug}")
            ->assertOk()
            ->assertJsonPath('data.products.0.name', 'Sample Product')
            ->assertJsonPath('data.products.0.courses.0.title', 'Sample Course')
            ->assertJsonPath(
                'data.products.0.courses.0.template.blocks.0.title',
                'First steps'
            );
    }

    /** @test */
    public function public_submission_runs_pre_enrollment_workflow(): void
    {
        Event::fake([OrderPlaced::class]);
        $form = $this->makePublishedForm();

        $response = $this->postJson("/api/sales-forms/public/{$form->slug}/submit", [
            'name' => 'Jane Learner',
            'email' => 'jane@example.com',
            'password' => 'password123',
            'answers' => ['city' => 'Lagos'],
        ]);

        $response->assertStatus(201)
            ->assertJson(['success' => true])
            ->assertJsonStructure(['access_code', 'orders' => [['order_id', 'payment_url', 'status']]]);

        $user = User::where('email', 'jane@example.com')->first();
        $this->assertNotNull($user);

        // Provisional enrollment created.
        $enrollment = Enrollment::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('course_id', $this->course->id)
            ->first();
        $this->assertNotNull($enrollment);
        $this->assertTrue((bool) $enrollment->is_provisional);
        $this->assertEquals($form->id, $enrollment->sales_form_id);

        // Pending order created.
        $order = Order::withoutGlobalScopes()->where('user_id', $user->id)->first();
        $this->assertNotNull($order);
        $this->assertEquals(Order::STATUS_PENDING, $order->status);
        $this->assertEquals(Order::TYPE_SALES_FORM, $order->type);

        // The buyer gets the order_placed automation for the pending order.
        Event::assertDispatched(OrderPlaced::class, fn (OrderPlaced $event) => $event->order->id === $order->id);
    }

    /** @test */
    public function paid_submission_can_open_its_order_without_an_account_session(): void
    {
        Mail::fake();
        $form = $this->makePublishedForm();
        $submission = $this->postJson("/api/sales-forms/public/{$form->slug}/submit", [
            'name' => 'Guest Learner',
            'email' => 'guest-checkout@example.com',
            'password' => 'password123',
            'answers' => ['city' => 'Douala'],
        ])->assertCreated();

        $orderId = $submission->json('orders.0.order_id');
        $token = $submission->json('orders.0.checkout_token');
        $this->assertNotEmpty($token);

        $this->getJson("/api/sales-forms/orders/{$orderId}/checkout?checkout_token=".urlencode($token))
            ->assertOk()
            ->assertJsonPath('data.id', $orderId)
            ->assertJsonMissingPath('data.billing_email');

        $this->getJson("/api/sales-forms/orders/{$orderId}/checkout?checkout_token=invalid")
            ->assertForbidden();

        $this->postJson("/api/sales-forms/orders/{$orderId}/continue-payment", [
            'payment_method' => 'stripe',
            'checkout_token' => 'invalid',
        ])->assertForbidden();

        session()->forget('current_environment_id');
        $this->postJson("/api/sales-forms/orders/{$orderId}/continue-payment", [
            'payment_method' => 'unconfigured_gateway',
            'checkout_token' => $token,
        ])->assertStatus(400)->assertJsonPath('message', 'Payment method not available');
        $this->assertSame($this->environment->id, session('current_environment_id'));

        $this->travel(2)->days();
        $this->getJson("/api/sales-forms/orders/{$orderId}/checkout?checkout_token=".urlencode($token))
            ->assertForbidden();
    }

    /** @test */
    public function existing_global_user_is_added_to_form_environment_without_creating_a_second_account(): void
    {
        $form = $this->makePublishedForm();
        $existingUser = User::factory()->create([
            'email' => 'existing@example.com',
            'password' => 'existing-password',
            'role' => 'learner',
        ]);

        $response = $this->postJson("/api/sales-forms/public/{$form->slug}/submit", [
            'name' => 'Existing Learner',
            'email' => 'existing@example.com',
            'password' => 'different-password',
            'answers' => ['city' => 'Douala'],
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'user_existed' => true,
                'email' => 'existing@example.com',
            ])
            ->assertJsonPath(
                'message',
                'An account with this email already exists. We have added this space to your account. Log in with your existing KURSA password to continue.'
            );

        $this->getJson('/api/sales-forms/orders/'.$response->json('orders.0.order_id').'/checkout?checkout_token='
            .urlencode($response->json('orders.0.checkout_token')))
            ->assertOk();

        $this->assertSame(1, User::where('email', 'existing@example.com')->count());
        $this->assertDatabaseHas('environment_user', [
            'environment_id' => $this->environment->id,
            'user_id' => $existingUser->id,
            'role' => 'learner',
            'use_environment_credentials' => false,
        ]);

        $this->assertNotNull(
            Enrollment::withoutGlobalScopes()
                ->where('user_id', $existingUser->id)
                ->where('course_id', $this->course->id)
                ->where('environment_id', $this->environment->id)
                ->first()
        );
    }

    /** @test */
    public function completing_order_lifts_provisional_access(): void
    {
        $form = $this->makePublishedForm();

        $this->postJson("/api/sales-forms/public/{$form->slug}/submit", [
            'name' => 'Jane Learner',
            'email' => 'jane@example.com',
            'password' => 'password123',
            'answers' => ['city' => 'Lagos'],
        ])->assertStatus(201);

        $user = User::where('email', 'jane@example.com')->first();
        $order = Order::withoutGlobalScopes()->where('user_id', $user->id)->firstOrFail();

        $this->actingAs($this->trainer)
            ->withHeader('X-Frontend-Domain', $this->environment->primary_domain)
            ->postJson("/api/sales-forms/orders/{$order->id}/complete")
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertEquals(
            Order::STATUS_COMPLETED,
            Order::withoutGlobalScopes()->find($order->id)->status
        );

        $enrollment = Enrollment::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('course_id', $this->course->id)
            ->first();
        $this->assertFalse((bool) $enrollment->is_provisional);
    }

    public function test_online_completion_upgrades_only_the_purchased_enrollment_and_preserves_progress(): void
    {
        $form = $this->makePublishedForm();
        $learner = User::factory()->create();
        $otherLearner = User::factory()->create();
        $otherEnvironment = Environment::factory()->create(['owner_id' => $this->trainer->id]);
        $otherCourse = Course::create([
            'title' => 'Unpurchased course',
            'environment_id' => $otherEnvironment->id,
            'created_by' => $this->trainer->id,
            'template_id' => $this->course->template_id,
        ]);
        $attributes = [
            'course_id' => $this->course->id,
            'user_id' => $learner->id,
            'environment_id' => $this->environment->id,
            'status' => Enrollment::STATUS_IN_PROGRESS,
            'is_provisional' => true,
            'sales_form_id' => $form->id,
            'progress_percentage' => 25,
            'last_activity_at' => now()->subDay(),
        ];
        $enrollment = Enrollment::create($attributes);
        $otherUserEnrollment = Enrollment::create(array_replace($attributes, ['user_id' => $otherLearner->id]));
        $otherTenantEnrollment = Enrollment::create(array_replace($attributes, [
            'environment_id' => $otherEnvironment->id,
            'course_id' => $otherCourse->id,
        ]));
        $before = $enrollment->getAttributes();
        $order = Order::create([
            'user_id' => $learner->id,
            'environment_id' => $this->environment->id,
            'order_number' => 'ORD-ONLINE-ACCESS',
            'type' => Order::TYPE_SALES_FORM,
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 50,
            'currency' => 'USD',
        ]);
        $order->items()->create([
            'product_id' => $this->product->id,
            'quantity' => 1,
            'price' => 50,
            'total' => 50,
        ]);

        $listener = new ProcessOrderItems;
        $listener->handle(new OrderCompleted($order));
        $listener->handle(new OrderCompleted($order));

        $enrollment->refresh();
        $this->assertFalse($enrollment->is_provisional);
        foreach (['status', 'progress_percentage', 'last_activity_at', 'enrolled_at', 'sales_form_id'] as $field) {
            $this->assertEquals($before[$field], $enrollment->getAttributes()[$field], $field);
        }
        $this->assertTrue($otherUserEnrollment->fresh()->is_provisional);
        $this->assertTrue($otherTenantEnrollment->fresh()->is_provisional);
        $this->assertSame(3, Enrollment::withoutGlobalScopes()->count());
    }

    /** @test */
    public function free_product_submission_completes_order_and_grants_full_access(): void
    {
        Mail::fake();

        $freeProduct = Product::create([
            'name' => 'Free Course Product',
            'slug' => 'free-course-product',
            'price' => 0,
            'is_free' => true,
            'currency' => 'USD',
            'status' => 'active',
            'environment_id' => $this->environment->id,
            'created_by' => $this->trainer->id,
        ]);
        $freeProduct->courses()->attach($this->course->id);

        $form = SalesForm::create([
            'environment_id' => $this->environment->id,
            'created_by' => $this->trainer->id,
            'title' => 'Free Lead Form',
            'slug' => 'free-lead-form',
            'status' => SalesForm::STATUS_PUBLISHED,
        ]);
        $form->products()->attach($freeProduct->id);

        $response = $this->postJson("/api/sales-forms/public/{$form->slug}/submit", [
            'name' => 'Free Learner',
            'email' => 'free@example.com',
            'password' => 'password123',
            'answers' => ['city' => 'Test City'],
        ]);

        $response->assertStatus(201)
            ->assertJson(['success' => true])
            ->assertJsonPath('orders.0.status', Order::STATUS_COMPLETED)
            ->assertJsonPath('orders.0.payment_type', 'free')
            ->assertJsonPath('orders.0.payment_url', null);

        $user = User::where('email', 'free@example.com')->first();
        $this->assertNotNull($user);

        // The free order is completed immediately, with no payment link.
        $order = Order::withoutGlobalScopes()->where('user_id', $user->id)->first();
        $this->assertNotNull($order);
        $this->assertEquals(Order::STATUS_COMPLETED, $order->status);

        // The learner is granted a real (non-provisional) enrollment right away.
        $enrollment = Enrollment::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('course_id', $this->course->id)
            ->first();
        $this->assertNotNull($enrollment);
        $this->assertFalse((bool) $enrollment->is_provisional);

        // With no payable orders, the submission itself is completed.
        $submission = SalesFormSubmission::where('user_id', $user->id)->first();
        $this->assertNotNull($submission);
        $this->assertEquals(SalesFormSubmission::STATUS_COMPLETED, $submission->status);
    }

    /** @test */
    public function free_digital_product_submission_delivers_assets(): void
    {
        Mail::fake();

        $freeDigital = Product::create([
            'name' => 'Free Digital Product',
            'slug' => 'free-digital-product',
            'price' => 0,
            'is_free' => true,
            'requires_fulfillment' => true,
            'product_type' => 'digital',
            'currency' => 'USD',
            'status' => 'active',
            'environment_id' => $this->environment->id,
            'created_by' => $this->trainer->id,
        ]);

        $asset = ProductAsset::create([
            'product_id' => $freeDigital->id,
            'asset_type' => 'external_link',
            'external_url' => 'https://example.com/free.pdf',
            'title' => 'Free Guide',
            'is_active' => true,
        ]);

        $form = SalesForm::create([
            'environment_id' => $this->environment->id,
            'created_by' => $this->trainer->id,
            'title' => 'Free Digital Form',
            'slug' => 'free-digital-form',
            'status' => SalesForm::STATUS_PUBLISHED,
        ]);
        $form->products()->attach($freeDigital->id);

        $response = $this->postJson("/api/sales-forms/public/{$form->slug}/submit", [
            'name' => 'Digital Learner',
            'email' => 'digital@example.com',
            'password' => 'password123',
            'answers' => ['city' => 'Test City'],
        ]);

        $response->assertStatus(201)
            ->assertJson(['success' => true])
            ->assertJsonPath('orders.0.payment_type', 'free');

        $user = User::where('email', 'digital@example.com')->first();
        $this->assertNotNull($user);

        // The free digital product's asset is delivered to the learner.
        $delivery = AssetDelivery::where('user_id', $user->id)->first();
        $this->assertNotNull($delivery);
        $this->assertEquals($asset->id, $delivery->product_asset_id);
        $this->assertEquals(AssetDelivery::STATUS_ACTIVE, $delivery->status);
    }

    /** @test */
    public function guest_checkout_creates_an_account_and_queues_password_links(): void
    {
        Mail::fake();
        $form = $this->makePublishedForm();

        SalesFormField::create([
            'sales_form_id' => $form->id,
            'type' => 'phone',
            'field_key' => 'phone_whatsapp_1',
            'label' => 'Phone / WhatsApp',
            'is_required' => true,
            'order' => 1,
        ]);

        $this->postJson("/api/sales-forms/public/{$form->slug}/submit", [
            'name' => 'Invalid Number',
            'email' => 'invalid-number@example.com',
            'answers' => ['phone_whatsapp_1' => '+376699000001'],
        ])->assertUnprocessable()->assertJsonValidationErrors('answers.phone_whatsapp_1');

        $this->assertDatabaseMissing('users', ['email' => 'invalid-number@example.com']);

        $response = $this->withHeader('User-Agent', 'MetaTest/1.0')
            ->postJson("/api/sales-forms/public/{$form->slug}/submit", [
                'name' => 'Guest Learner',
                'email' => 'guest-password@example.com',
                'answers' => [
                    'city' => 'Douala',
                    'phone_whatsapp_1' => '+237 6 81 68 59 01',
                ],
                'meta' => [
                    'fbp' => 'fb.1.1700000000000.111111111.ABCDEF',
                    'fbc' => 'fb.1.1700000000000.AbCdEfGh.ABCDEF',
                    'referrer_url' => 'https://l.facebook.com/',
                ],
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user_existed', false);

        $user = User::where('email', 'guest-password@example.com')->firstOrFail();
        $this->assertNotEmpty($user->password);
        $this->assertSame('+237681685901', $user->whatsapp_number);
        $order = Order::withoutGlobalScopes()->findOrFail($response->json('orders.0.order_id'));
        $this->assertSame('+237681685901', $order->phone_number);
        $this->assertSame('+237681685901', $order->salesFormSubmission->phone);
        $this->assertSame('+237681685901', $order->salesFormSubmission->answers['phone_whatsapp_1']);

        Mail::assertQueued(WelcomeToEnvironment::class, function (WelcomeToEnvironment $mail) use ($user) {
            return $mail->hasTo($user->email)
                && is_string($mail->passwordSetupUrl)
                && str_contains($mail->passwordSetupUrl, '/p/');
        });

        $this->assertDatabaseHas('environment_user', [
            'environment_id' => $this->environment->id,
            'user_id' => $user->id,
        ]);

        $submission = SalesFormSubmission::withoutGlobalScopes()
            ->where('email', 'guest-password@example.com')
            ->firstOrFail();

        $this->assertNull($submission->meta_fbp);
        $this->assertNull($submission->meta_fbc);
        $this->assertNull($submission->referrer_url);
        $this->assertNull($submission->client_ip);
        $this->assertNull($submission->client_user_agent);
        $response->assertJsonPath('meta_registration_event_id', null);
    }

    public function test_real_form_submission_stores_opt_in_and_accepts_a_long_click_identifier(): void
    {
        Event::fake([MetaSalesFormCompleted::class]);
        Mail::fake();
        $this->environment->update(['primary_domain' => 'bootcamps.csl-brands.com', 'domain_verified_at' => now()]);
        config(['services.meta_conversions.access_token' => 'synthetic-token']);
        $form = $this->makePublishedForm();
        $fbc = 'fb.1.1700000000000.'.str_repeat('A', 350);
        $payload = [
            'name' => 'Synthetic Learner',
            'email' => 'synthetic-learner@example.test',
            'answers' => ['city' => 'Douala'],
            'meta' => [
                'ads_measurement_consent' => true,
                'consent_version' => MetaConversionsService::ADS_CONSENT_VERSION,
                'fbp' => 'fb.1.1700000000000.12345',
                'fbc' => $fbc,
                'referrer_url' => 'https://example.test/?internal_token=fictional',
            ],
        ];
        $headers = ['Origin' => 'https://bootcamps.csl-brands.com', 'User-Agent' => 'MetaTest/1.0'];
        $response = $this->postJson("/api/sales-forms/public/{$form->slug}/submit", $payload, $headers)->assertCreated();
        $id = $response->json('submission_id');
        $response->assertJsonPath('meta_registration_event_id', 'registration:submission:'.$id);
        $submission = SalesFormSubmission::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame($fbc, $submission->meta_fbc);
        $this->assertNull($submission->referrer_url);
        $this->assertTrue(MarketingConsent::isGranted($submission, MetaConversionsService::ADS_CONSENT_CHANNEL));
        Event::assertDispatched(MetaSalesFormCompleted::class, fn (MetaSalesFormCompleted $event) => $event->createdLearnerAccount && $event->submission->id === $id);

        $payload['meta']['fbc'] = ['malformed-do-not-block'];
        $this->postJson("/api/sales-forms/public/{$form->slug}/submit", $payload, $headers)->assertCreated()
            ->assertJsonPath('meta_registration_event_id', null)->assertJsonPath('user_existed', true);
        $this->assertNull(SalesFormSubmission::withoutGlobalScopes()->latest('id')->firstOrFail()->meta_fbc);
    }
}
