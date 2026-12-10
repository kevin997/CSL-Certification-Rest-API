<?php

namespace Tests\Feature;

use App\Models\Environment;
use App\Models\MarketingConsent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SalesForm;
use App\Models\SalesFormSubmission;
use App\Models\Transaction;
use App\Models\User;
use App\Services\MetaConversionsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaConversionsServiceTest extends TestCase
{
    use RefreshDatabase;

    private Environment $environment;

    private User $user;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta_conversions.pixel_id' => '1636552768056179',
            'services.meta_conversions.access_token' => 'test-token',
            'services.meta_conversions.api_version' => 'v23.0',
        ]);

        $this->user = User::factory()->create([
            'email' => 'buyer@example.com',
            'whatsapp_number' => '+237681685901',
        ]);

        $this->environment = Environment::factory()->create([
            'owner_id' => $this->user->id,
            'primary_domain' => 'bootcamps.csl-brands.com',
            'domain_verified_at' => now(),
        ]);

        $product = Product::create([
            'name' => 'Media Buying Bootcamp',
            'slug' => 'media-buying-bootcamp',
            'price' => 8.38,
            'currency' => 'USD',
            'status' => 'active',
            'environment_id' => $this->environment->id,
            'created_by' => $this->user->id,
        ]);

        $this->order = Order::withoutGlobalScopes()->create([
            'user_id' => $this->user->id,
            'environment_id' => $this->environment->id,
            'order_number' => 'ORD-META1',
            'status' => Order::STATUS_PENDING,
            'type' => Order::TYPE_STOREFRONT,
            'total_amount' => 8.38,
            'currency' => 'USD',
            'billing_email' => 'buyer@example.com',
            'billing_name' => 'Buyer Name',
        ]);

        OrderItem::create([
            'order_id' => $this->order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 8.38,
            'discount' => 0,
            'total' => 8.38,
            'is_subscription' => false,
        ]);
    }

    public function test_initiate_checkout_uses_a_deduplicated_event_and_order_content(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        app(MetaConversionsService::class)->initiateCheckout($this->order);

        Http::assertSent(function (Request $request) {
            $event = $request->data()['data'][0] ?? [];

            return $event['event_name'] === 'InitiateCheckout'
                && $event['event_id'] === 'InitiateCheckout:order:'.$this->order->id
                && $event['custom_data']['value'] === 8.38
                && $event['custom_data']['currency'] === 'USD'
                && $event['custom_data']['content_name'] === 'Media Buying Bootcamp'
                && $event['custom_data']['content_ids'] === [(string) $this->order->items()->value('product_id')];
        });
    }

    public function test_purchase_uses_the_same_event_id_as_the_browser_success_page(): void
    {
        $this->order->update(['status' => Order::STATUS_COMPLETED]);
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        app(MetaConversionsService::class)->purchase($this->order->fresh());

        Http::assertSent(function (Request $request) {
            $event = $request->data()['data'][0] ?? [];

            return $event['event_name'] === 'Purchase'
                && $event['event_id'] === 'purchase:order:'.$this->order->id
                && $event['custom_data']['value'] === 8.38
                && $event['custom_data']['content_name'] === 'Media Buying Bootcamp';
        });
    }

    public function test_opted_in_registration_contains_validated_hashed_email_and_is_delivered_once(): void
    {
        $submission = $this->submission();
        $this->grantAdsConsent($submission);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        config(['services.meta_conversions.pixel_ids' => ['123456'], 'services.meta_conversions.attribution_pixel_id' => '1636552768056179']);
        $meta = app(MetaConversionsService::class);
        $meta->formCompleted($submission, true);
        $meta->formCompleted($submission, true);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/123456/events'));

        Http::assertSent(function (Request $request) use ($submission) {
            $event = $request->data()['data'][0] ?? [];

            return $event['event_name'] === 'CompleteRegistration'
                && $event['event_time'] === $submission->created_at->timestamp
                && $event['event_id'] === 'registration:submission:'.$submission->id
                && $event['event_source_url'] === 'https://bootcamps.csl-brands.com/forms/media-buying'
                && $event['custom_data'] === ['content_name' => 'Media Buying']
                && $event['user_data'] === [
                    'em' => hash('sha256', 'buyer@example.test'),
                    'fbp' => 'fb.1.1700000000000.111111111',
                    'fbc' => 'fb.1.1700000000000.'.str_repeat('A', 300),
                    'client_ip_address' => '192.0.2.10',
                    'client_user_agent' => 'Synthetic Test/1.0',
                ]
                && ! str_contains($request->body(), 'buyer@example.test');
        });
        Http::assertSent(fn (Request $request) => $request['data'][0]['event_name'] === 'Lead'
            && $request['data'][0]['event_id'] === 'lead:submission:'.$submission->id);
    }

    public function test_existing_learner_submission_only_records_a_lead(): void
    {
        $submission = $this->submission();
        $this->grantAdsConsent($submission);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        app(MetaConversionsService::class)->formCompleted($submission, false);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['data'][0]['event_name'] === 'Lead');
    }

    public function test_form_event_ignores_reminder_consent_and_still_requires_the_verified_tenant(): void
    {
        $submission = $this->submission();
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $meta = app(MetaConversionsService::class);
        MarketingConsent::grant($submission, 'email', 'sales_form', SalesFormSubmission::MARKETING_TERMS_VERSION, now());

        // Reminder-only consent no longer suppresses ad measurement.
        $meta->formCompleted($submission, true);
        Http::assertSentCount(2);

        $this->environment->update(['primary_domain' => 'another.csl-brands.com']);
        $meta->formCompleted($submission->fresh(), true);

        Http::assertSentCount(2);
    }

    public function test_only_a_verified_paid_sales_form_order_sends_purchase(): void
    {
        $submission = $this->submission();
        $this->grantAdsConsent($submission);
        $this->order->forceFill([
            'type' => Order::TYPE_SALES_FORM,
            'sales_form_submission_id' => $submission->id,
        ])->save();
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $meta = app(MetaConversionsService::class);
        $meta->purchase($this->order);
        $this->order->update(['status' => Order::STATUS_COMPLETED]);
        $meta->purchase($this->order);
        Http::assertNothingSent();

        $payment = Transaction::create([
            'environment_id' => $this->environment->id,
            'order_id' => $this->order->id,
            'customer_id' => $this->user->id,
            'customer_email' => 'buyer@example.test',
            'payment_method' => 'stripe',
            'amount' => 1.01,
            'total_amount' => 1.01,
            'currency' => 'USD',
            'status' => Transaction::STATUS_COMPLETED,
            'verified_at' => now(),
            'paid_at' => now(),
        ]);
        $meta->purchase($this->order);
        Http::assertNothingSent();

        $payment->update(['amount' => 8.38, 'total_amount' => 8.38]);
        $meta->purchase($this->order);
        $meta->purchase($this->order);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['data'][0]['event_name'] === 'Purchase'
            && $request['data'][0]['event_id'] === 'purchase:order:'.$this->order->id
            && $request['data'][0]['user_data']['em'] === hash('sha256', 'buyer@example.test'));
    }

    public function test_partial_failure_retries_the_failed_event_without_resending_the_accepted_one(): void
    {
        $submission = $this->submission();
        $this->grantAdsConsent($submission);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::sequence()->pushStatus(503)
            ->push(['events_received' => 1])->push(['events_received' => 1])]);
        $meta = app(MetaConversionsService::class);

        try {
            $meta->formCompleted($submission, true);
            $this->fail('Delivery should signal retry.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Meta form delivery pending retry', $error->getMessage());
        }
        $this->travel(61)->seconds();
        $meta->formCompleted($submission, true);
        Http::assertSentCount(3);
        $events = collect(Http::recorded())->map(fn ($pair) => $pair[0]['data'][0]['event_name'])->all();
        $this->assertSame(['Lead', 'CompleteRegistration', 'Lead'], $events);
    }

    public function test_recovery_selects_paid_form_orders_for_the_exact_dataset(): void
    {
        $submission = $this->submission();
        $this->order->forceFill([
            'type' => Order::TYPE_SALES_FORM,
            'sales_form_submission_id' => $submission->id,
        ])->save();
        Transaction::create([
            'environment_id' => $this->environment->id,
            'order_id' => $this->order->id,
            'customer_id' => $this->user->id,
            'customer_email' => 'buyer@example.test',
            'payment_method' => 'stripe',
            'amount' => 8.38,
            'total_amount' => 8.38,
            'currency' => 'USD',
            'status' => Transaction::STATUS_COMPLETED,
            'verified_at' => now(),
            'paid_at' => now(),
        ]);
        config(['services.meta_conversions.pixel_ids' => ['123456'], 'services.meta_conversions.attribution_pixel_id' => '1636552768056179']);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        // No ads-consent row is required: the purchase is measured regardless
        // of whether the visitor answered the removed opt-in.
        $this->artisan('meta:reconcile-purchases')->expectsOutput('Reconciled 1 confirmed paid orders.')->assertSuccessful();
        $this->artisan('meta:reconcile-purchases')->expectsOutput('Reconciled 0 confirmed paid orders.')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/1636552768056179/events'));
    }

    public function test_form_events_are_delivered_once_to_each_authorized_pixel(): void
    {
        config(['services.meta_conversions.pixel_ids' => ['1517457506666848']]);
        $submission = $this->submission();
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $meta = app(MetaConversionsService::class);

        $meta->formCompleted($submission, true);
        $meta->formCompleted($submission, true);

        Http::assertSentCount(4);
        $this->assertEqualsCanonicalizing([
            ['1517457506666848', 'Lead'],
            ['1636552768056179', 'Lead'],
            ['1517457506666848', 'CompleteRegistration'],
            ['1636552768056179', 'CompleteRegistration'],
        ], collect(Http::recorded())->map(fn ($pair) => [
            basename(dirname(parse_url($pair[0]->url(), PHP_URL_PATH))),
            $pair[0]['data'][0]['event_name'],
        ])->all());
    }

    public function test_recovery_delivers_to_the_missing_pixel_without_resending_the_accepted_purchase(): void
    {
        config(['services.meta_conversions.pixel_ids' => ['1517457506666848']]);
        $submission = $this->submission();
        $this->order->forceFill([
            'type' => Order::TYPE_SALES_FORM,
            'sales_form_submission_id' => $submission->id,
        ])->save();
        $paidAt = now()->subHours(2);
        Transaction::create([
            'environment_id' => $this->environment->id,
            'order_id' => $this->order->id,
            'customer_id' => $this->user->id,
            'customer_email' => 'buyer@example.test',
            'payment_method' => 'stripe',
            'amount' => 8.38,
            'total_amount' => 8.38,
            'currency' => 'USD',
            'status' => Transaction::STATUS_COMPLETED,
            'verified_at' => $paidAt,
            'paid_at' => $paidAt,
        ]);
        DB::table('meta_purchase_recovery_state')->where('id', 1)->update(['started_at' => now()->subDay()]);
        DB::table('meta_purchase_deliveries')->insert([
            'order_id' => $this->order->id,
            'pixel_id' => '1517457506666848',
            'event_time' => $paidAt,
            'available_at' => $paidAt,
            'attempts' => 1,
            'delivered_at' => $paidAt->copy()->addSeconds(2),
            'last_http_status' => 200,
            'created_at' => $paidAt,
            'updated_at' => $paidAt,
        ]);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        $this->artisan('meta:reconcile-purchases')->expectsOutput('Reconciled 1 confirmed paid orders.')->assertSuccessful();
        $this->artisan('meta:reconcile-purchases')->expectsOutput('Reconciled 0 confirmed paid orders.')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/1636552768056179/events')
            && $request['data'][0]['event_name'] === 'Purchase'
            && $request['data'][0]['event_id'] === 'purchase:order:'.$this->order->id
            && $request['data'][0]['event_time'] === $paidAt->timestamp);
        $this->assertDatabaseHas('meta_purchase_deliveries', [
            'order_id' => $this->order->id,
            'pixel_id' => '1517457506666848',
            'attempts' => 1,
            'delivered_at' => $paidAt->copy()->addSeconds(2)->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('meta_purchase_deliveries', [
            'order_id' => $this->order->id,
            'pixel_id' => '1636552768056179',
            'attempts' => 1,
            'last_http_status' => 200,
        ]);
    }

    public function test_partner_dataset_measures_without_separate_consent_and_uses_its_own_token(): void
    {
        $this->travelTo(now()->startOfSecond());
        $third = MetaConversionsService::BOOTCAMPS_PARTNER_PIXEL;
        config([
            'services.meta_conversions.pixel_ids' => [$third, '1517457506666848'],
            'services.meta_conversions.bootcamps_partner_enabled' => true,
            'services.meta_conversions.bootcamps_partner_access_token' => 'third-fixture-token',
            'services.meta_conversions.bootcamps_partner_start_at' => now()->subMinute()->utc()->format('Y-m-d\\TH:i:s\\Z'),
            'services.meta_conversions.bootcamps_partner_environment_id' => $this->environment->id,
        ]);
        $submission = $this->submission();
        $this->order->update(['type' => Order::TYPE_SALES_FORM, 'sales_form_submission_id' => $submission->id]);
        Transaction::withoutGlobalScopes()->create([
            'transaction_id' => 'TXN-META-PARTNER', 'environment_id' => $this->environment->id,
            'order_id' => $this->order->id, 'amount' => 8.38, 'total_amount' => 8.38, 'currency' => 'USD',
            'status' => Transaction::STATUS_COMPLETED, 'verified_at' => now(), 'paid_at' => now(),
        ]);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $meta = app(MetaConversionsService::class);
        $this->assertNotContains($third, $meta->pixelIds());
        $this->assertNotContains($third, $meta->browserPixels('https://bootcamps.csl-brands.com'));
        $meta->formCompleted($submission, true);
        $meta->initiateCheckout($this->order->fresh());
        foreach (['Lead', 'CompleteRegistration', 'InitiateCheckout'] as $event) {
            Http::assertSent(fn (Request $r) => str_contains($r->url(), '/'.$third.'/events')
                && $r['data'][0]['event_name'] === $event);
        }
        $meta->purchase($this->order->fresh());
        $meta->purchase($this->order->fresh());
        Http::assertSentCount(15);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/'.$third.'/events')
            && $r->hasHeader('Authorization', 'Bearer third-fixture-token')
            && $r['data'][0]['event_name'] === 'Purchase'
            && $r['data'][0]['event_id'] === 'purchase:order:'.$this->order->id
            && $r['data'][0]['user_data'] === ['em' => hash('sha256', 'buyer@example.test')]);
        Http::assertNotSent(fn (Request $r) => ! str_contains($r->url(), '/'.$third.'/events')
            && $r->hasHeader('Authorization', 'Bearer third-fixture-token'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/'.$third.'/events')
            && $r->hasHeader('Authorization', 'Bearer third-fixture-token')
            && $r['data'][0]['event_name'] === 'Subscribe'
            && $r['data'][0]['event_id'] === 'subscribe:order:'.$this->order->id
            && $r['data'][0]['user_data'] === ['em' => hash('sha256', 'buyer@example.test')]);

        // A missing partner Subscribe is recovered even after all Purchase and
        // primary Subscribe deliveries have been accepted.
        DB::table('meta_subscribe_deliveries')->where('pixel_id', $third)->delete();
        Http::swap(new Factory);
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $this->artisan('meta:reconcile-purchases')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/'.$third.'/events')
            && $r['data'][0]['event_name'] === 'Subscribe');
        $this->artisan('meta:reconcile-purchases')->assertSuccessful();
        Http::assertSentCount(1);

    }

    public function test_partner_destination_cannot_be_enabled_without_an_exact_live_bootcamps_scope(): void
    {
        $meta = app(MetaConversionsService::class);
        config([
            'services.meta_conversions.bootcamps_partner_enabled' => true,
            'services.meta_conversions.bootcamps_partner_start_at' => now()->subMinute()->utc()->format('Y-m-d\\TH:i:s\\Z'),
            'services.meta_conversions.bootcamps_partner_environment_id' => $this->environment->id,
        ]);
        $this->assertNull($meta->bootcampsPartnerPixel());
        config(['services.meta_conversions.bootcamps_partner_access_token' => 'third-fixture-token']);
        $this->assertFalse($meta->offersBootcampsPartnerMeasurement($this->environment, 'https://other.example.test'));
        $this->assertTrue($meta->offersBootcampsPartnerMeasurement($this->environment, 'https://bootcamps.csl-brands.com'));
        config(['services.meta_conversions.bootcamps_partner_environment_id' => $this->environment->id + 1]);
        $this->assertFalse($meta->offersBootcampsPartnerMeasurement($this->environment, 'https://bootcamps.csl-brands.com'));
    }

    private function submission(): SalesFormSubmission
    {
        $form = SalesForm::withoutGlobalScopes()->create([
            'environment_id' => $this->environment->id,
            'created_by' => $this->user->id,
            'title' => 'Media Buying',
            'slug' => 'media-buying',
            'status' => 'published',
        ]);

        return SalesFormSubmission::withoutGlobalScopes()->create([
            'sales_form_id' => $form->id,
            'environment_id' => $this->environment->id,
            'user_id' => $this->user->id,
            'access_code' => 'META1234',
            'name' => 'Buyer Name',
            'email' => ' Buyer@Example.Test ',
            'phone' => '+237681685901',
            'status' => 'pending',
            'answers' => ['dob' => '2000-01-01', 'gender' => 'male', 'email' => 'someone-else@example.test'],
            'meta_fbp' => 'fb.1.1700000000000.111111111',
            'meta_fbc' => 'fb.1.1700000000000.'.str_repeat('A', 300),
            'client_ip' => '192.0.2.10',
            'client_user_agent' => 'Synthetic Test/1.0',
        ]);
    }

    private function grantAdsConsent(SalesFormSubmission $submission): void
    {
        MarketingConsent::grant($submission, MetaConversionsService::ADS_CONSENT_CHANNEL, 'sales_form',
            MetaConversionsService::ADS_CONSENT_VERSION, now());
    }
}
