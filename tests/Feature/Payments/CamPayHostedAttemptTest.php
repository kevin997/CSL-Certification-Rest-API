<?php

namespace Tests\Feature\Payments;

use App\Models\Environment;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Commission\CommissionService;
use App\Services\PaymentGateways\CamPayHostedAttempt;
use App\Services\Payments\WebhookProcessor;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class CamPayHostedAttemptTest extends TestCase
{
    public function test_link_claim_survives_retries_and_only_remote_exact_receipt_is_accepted(): void
    {
        self::assertSame('sqlite', config('database.default'));
        self::assertSame(':memory:', config('database.connections.sqlite.database'));
        self::assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        config(['app.url' => 'https://api.example.test']);
        $space = Environment::factory()->create(['is_active' => true, 'domain_verified_at' => now()]);
        $buyer = User::factory()->create();
        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->forceCreate(['environment_id' => $space->id, 'gateway_name' => 'CamPay', 'code' => 'campay', 'mode' => 'live', 'status' => true, 'settings' => ['access_token' => Crypt::encryptString('synthetic-token'), 'webhook_secret' => Crypt::encryptString('callback-secret')]]);
        $createOrder = fn ($n) => Order::withoutGlobalScopes()->forceCreate(['environment_id' => $space->id, 'user_id' => $buyer->id, 'order_number' => 'CP-'.$n, 'status' => 'pending', 'type' => Order::TYPE_STOREFRONT, 'total_amount' => '1000', 'currency' => 'XAF', 'billing_email' => 'buyer@example.test']);
        $order = $createOrder(1);
        $other = $createOrder(2);
        $this->mock(CommissionService::class)->shouldReceive('calculateTransactionAmountsWithCommissionIncluded')->andReturn(['total_amount' => 1000, 'fee_amount' => 0, 'tax_amount' => 0, 'tax_rate' => 0, 'tax_zone' => null]);
        $uuid = '776230e1-67a0-41ad-8c83-72f7af56db1f';
        $posts = $gets = 0;
        $ref = null;
        $status = 'SUCCESSFUL';
        Http::preventStrayRequests();
        Http::fake(function (Request $r) use (&$posts, &$gets, &$ref, &$status, $uuid) {
            self::assertTrue($r->hasHeader('Authorization', 'Token synthetic-token'));
            if ($r->method() === 'POST') {
                $posts++;
                self::assertSame(0, DB::transactionLevel());
                self::assertSame('https://www.campay.net/api/get_payment_link/', $r->url());
                self::assertSame('MOMO', $r['payment_options']);
                self::assertSame('1000', $r['amount']);
                self::assertSame('XAF', $r['currency']);
                self::assertArrayNotHasKey('from', $r->data());
                $ref = $r['external_reference'];
                self::assertTrue(Transaction::withoutGlobalScopes()->where('transaction_id', $ref)->firstOrFail()->gateway_response['campay_dispatch_claimed']);

                return Http::response(['reference' => $uuid, 'link' => $posts === 1 ? 'https://www.campay.net/pay/order/abc' : 'https://unexpected.example.test/payment']);
            }
            $gets++;
            self::assertSame("https://www.campay.net/api/transaction/$uuid/", $r->url());

            return Http::response(['reference' => $uuid, 'external_reference' => $ref, 'currency' => 'XAF', 'amount' => $gets === 1 ? 999 : 1000, 'status' => $status]);
        });
        $svc = app(CamPayHostedAttempt::class);
        $start = $svc->startOrder($space->id, $order->id, $gateway->id);
        self::assertTrue($start['success']);
        self::assertSame($start['redirect_url'], $svc->startOrder($space->id, $order->id, $gateway->id)['redirect_url']);
        self::assertSame(1, $posts);
        try {
            $svc->verified($space->id + 1000, $start['transaction']->id);
            self::fail('Wrong tenant accepted');
        } catch (ModelNotFoundException $expected) {
        }
        self::assertSame(0, $gets);
        try {
            $svc->verified($space->id, $start['transaction']->id);
            self::fail('Wrong amount accepted');
        } catch (\RuntimeException $expected) {
            self::assertSame('CamPay receipt does not match the expected collection.', $expected->getMessage());
        }
        self::assertTrue($svc->verified($space->id, $start['transaction']->id));
        $status = 'PENDING';
        self::assertSame('pending', $svc->reconcile($space->id, $start['transaction']->id));
        $status = 'FAILED';
        self::assertSame('refused', $svc->reconcile($space->id, $start['transaction']->id));
        self::assertSame($start['redirect_url'], $svc->startOrder($space->id, $order->id, $gateway->id)['redirect_url']);
        self::assertSame(1, $posts);
        $status = 'SUCCESSFUL';
        $before = $gets;
        try {
            $svc->reconcile($space->id, $start['transaction']->id, $uuid, 'not-valid');
            self::fail('Invalid webhook accepted');
        } catch (HttpExceptionInterface $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertSame($before, $gets);
        $this->mock(WebhookProcessor::class)->shouldReceive('settle')->once()
            ->withArgs(fn ($txn, $outcome, $status, $payload, $notes, $options) => $outcome === 'completed' && $status === 'SUCCESSFUL' && $payload['reference'] === $uuid && $options['gateway_environment_id'] === $space->id && $options['provider_event_id'] === 'campay:'.$uuid)->andReturn('processed');
        self::assertSame('processed', $svc->reconcile($space->id, $start['transaction']->id));
        self::assertFalse($svc->startOrder($space->id, $other->id, $gateway->id)['success']);
        self::assertFalse($svc->startOrder($space->id, $other->id, $gateway->id)['success']);
        self::assertSame(2, $posts);
        $this->assertDatabaseCount('transactions', 2);
    }
}
