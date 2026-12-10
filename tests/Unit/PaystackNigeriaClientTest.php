<?php

namespace Tests\Unit;

use App\Services\PaymentGateways\PaystackNigeriaClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PaystackNigeriaClientTest extends TestCase
{
    public function test_initialization_sends_exact_ngn_amount_and_reference(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.paystack.co/transaction/initialize' => Http::response([
            'status'=>true, 'data'=>['reference'=>'kursa-abc-123','authorization_url'=>'https://checkout.paystack.com/demo123'],
        ])]);
        $client = new PaystackNigeriaClient('sk_test_fixture', 'sandbox');
        $this->assertSame('https://checkout.paystack.com/demo123', $client->initialize('kursa-abc-123', '5000.37', 'fixture@example.com'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['amount'] === '500037' && $request['currency'] === 'NGN'
            && $request['reference'] === 'kursa-abc-123' && $request->hasHeader('Authorization', 'Bearer sk_test_fixture'));
    }

    public function test_wrong_receipt_amount_currency_mode_and_reference_are_not_success(): void
    {
        Http::preventStrayRequests();
        $data = ['status'=>'success','reference'=>'kursa-abc-123','amount'=>500000,'currency'=>'NGN','domain'=>'test'];
        $seq = Http::sequence();
        foreach (['amount'=>500001,'currency'=>'USD','domain'=>'live','reference'=>'wrong-ref','status'=>'abandoned'] as $key=>$value) {
            $seq->push(['status'=>true,'data'=>[$key=>$value]+$data]);
        }
        $seq->push(['status'=>true,'data'=>$data]);
        Http::fake(['https://api.paystack.co/transaction/verify/kursa-abc-123'=>$seq]);
        $client = new PaystackNigeriaClient('sk_test_fixture', 'sandbox');
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($client->succeeded('kursa-abc-123', '5000.00'));
        }
        $this->assertTrue($client->succeeded('kursa-abc-123', '5000.00'));
    }

    public function test_webhook_supports_secret_rotation_and_rejects_stale_or_tampered_payload(): void
    {
        $now = 1796480000;
        $raw = '{"event":"charge.success"}';
        $key = 'whsec_test_fixture';
        $sig = hash_hmac('sha512', "$now.$raw", $key);
        $header = "t=$now,v1=whk_previous:".str_repeat('e', 128).",v1=whk_next:$sig";
        $keys = ['whk_previous'=>'whsec_previous','whk_next'=>$key];
        $this->assertTrue(PaystackNigeriaClient::validSignature($raw, $header, $keys, $now+300));
        $this->assertFalse(PaystackNigeriaClient::validSignature($raw, $header, $keys, $now+301));
        $this->assertFalse(PaystackNigeriaClient::validSignature($raw.' ', $header, $keys, $now));
        $this->assertFalse(PaystackNigeriaClient::validSignature($raw, "$header,t=$now", $keys, $now));
    }
}
