<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Services\MetaConversionsService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaConversionsServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.meta_conversions', [
            'pixel_id' => '123456',
            'access_token' => 'test-token',
            'api_version' => 'v23.0',
        ]);
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
    }

    public function test_purchase_requires_a_completed_paid_order_and_uses_stable_deduplication_id(): void
    {
        $order = new Order([
            'status' => Order::STATUS_PENDING,
            'total_amount' => 5000,
            'currency' => 'XAF',
            'order_number' => 'ORD-123',
            'billing_email' => 'Buyer@Example.com',
        ]);
        $order->id = 42;

        $service = app(MetaConversionsService::class);
        $service->purchase($order);
        Http::assertNothingSent();

        $order->status = Order::STATUS_COMPLETED;
        $service->purchase($order);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['data'][0]['event_name'] === 'Subscribe'
            && $request['data'][0]['event_id'] === 'subscribe:order:42');

        Http::assertSent(function ($request) {
            $event = $request['data'][0];

            return $event['event_name'] === 'Purchase'
                && $event['event_id'] === 'purchase:order:42'
                && $event['custom_data']['value'] === 5000.0
                && $event['custom_data']['currency'] === 'XAF'
                && $event['user_data']['em'] === hash('sha256', 'buyer@example.com')
                && ! str_contains($request->body(), 'Buyer@Example.com');
        });
    }

    public function test_pixel_ids_are_deduplicated_and_tenant_origins_are_exact(): void
    {
        config()->set('services.meta_conversions', [
            'pixel_id' => '123456',
            'pixel_ids' => ['654321', '123456', 'not-a-pixel'],
            'access_token' => 'test-token',
            'api_version' => 'v23.0',
        ]);

        $meta = app(MetaConversionsService::class);
        $this->assertEqualsCanonicalizing(['123456', '654321'], $meta->pixelIds());
        $this->assertSame([], $meta->browserPixels('https://bootcamps.csl-brands.com'));
        config(['services.meta_conversions.attribution_pixel_id' => '999999']);
        $this->assertSame([], $meta->browserPixels('https://bootcamps.csl-brands.com'));
        config(['services.meta_conversions.attribution_pixel_id' => '123456']);
        $this->assertSame(['123456'], $meta->browserPixels('https://bootcamps.csl-brands.com'));
        $this->assertSame([], $meta->browserPixels('https://other.csl-brands.com'));
        $this->assertSame([], $meta->browserPixels('https://bootcamps.csl-brands.com.evil.test'));
        $this->assertSame([], $meta->browserPixels('https://bootcamps.csl-brands.com/path'));
        $this->assertSame([], $meta->browserPixels(null));
        Http::assertNothingSent();
    }

    public function test_bootcamps_exposes_both_authorized_pixels_when_configured(): void
    {
        config([
            'services.meta_conversions.pixel_id' => '1636552768056179',
            'services.meta_conversions.pixel_ids' => ['1517457506666848', '999999'],
            'services.meta_conversions.attribution_hosts' => ['bootcamps.csl-brands.com'],
        ]);
        $meta = app(MetaConversionsService::class);
        $this->assertSame(['1517457506666848', '1636552768056179'], $meta->browserPixels('https://bootcamps.csl-brands.com'));

        config(['services.meta_conversions.attribution_pixel_id' => '1636552768056179']);
        $this->assertSame(['1636552768056179'], $meta->browserPixels('https://bootcamps.csl-brands.com'));
        config(['services.meta_conversions.attribution_pixel_id' => null]);

        config(['services.meta_conversions.pixel_id' => null]);
        $this->assertSame(['1517457506666848'], $meta->browserPixels('https://bootcamps.csl-brands.com'));

        config(['services.meta_conversions.attribution_hosts' => ['other.csl-brands.com']]);
        $this->assertSame([], $meta->browserPixels('https://other.csl-brands.com'));
        Http::assertNothingSent();
    }
}
