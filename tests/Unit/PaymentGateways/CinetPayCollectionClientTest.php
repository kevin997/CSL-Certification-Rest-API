<?php

namespace Tests\Unit\PaymentGateways;

use App\Services\PaymentGateways\CinetPayCollectionClient;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../app/Services/PaymentGateways/CinetPayCollectionClient.php';

final class CinetPayCollectionClientTest extends TestCase
{
    private const SESSION = ['merchant_transaction_id'=>'order-1','transaction_id'=>'provider-1','payment_token'=>'pay-token','notify_token'=>'notify-token','payment_url'=>'https://secure.cinetpay.co/checkout/pay-token'];
    private Factory $http;
    private CinetPayCollectionClient $client;
    protected function setUp(): void
    {
        $this->http = new Factory();
        $this->http->preventStrayRequests();
        $this->client = new CinetPayCollectionClient($this->http, 'sk_live_synthetic', 'example-only', true);
    }
    private function init(): array
    {
        return $this->client->initialize('order-1', 500, 'Course', 'a@example.org', 'Anne', 'Doe', 'https://example.org/ok', 'https://example.org/cancel', 'https://example.org/notify');
    }
    public function test_bound_initialization_and_verified_notification(): void
    {
        $this->http->fake([
            '*/oauth/login' => $this->http->response(['access_token'=>'test-jwt']),
            '*/payment' => $this->http->response(self::SESSION),
            '*/payment/pay-token' => $this->http->response(['code'=>100,'status'=>'SUCCESS'] + self::SESSION),
        ]);
        $session = $this->init();
        self::assertSame(self::SESSION, $session);
        self::assertTrue($this->client->confirmsPayment($session,self::SESSION));
        $this->http->assertSent(fn($req)=>$req->url()==='https://api.cinetpay.co/v1/payment' && $req['amount']===500 && $req['currency']==='XAF' && $req->hasHeader('Authorization','Bearer test-jwt'));
    }
    public function test_mismatched_notification_cannot_trigger_recheck(): void
    {
        foreach (['notify_token','merchant_transaction_id','transaction_id'] as $f) {
            self::assertFalse($this->client->confirmsPayment(self::SESSION, [$f=>'other'] + self::SESSION));
        }
        $this->http->assertNothingSent();
    }
    public function test_recheck_must_be_successful_and_match_both_references(): void
    {
        foreach ([['code'=>2001],['status'=>'PENDING'],['transaction_id'=>'wrong'],['merchant_transaction_id'=>'wrong']] as $bad) {
            $http = new Factory();
            $http->preventStrayRequests();
            $http->fake(['*/oauth/login'=>$http->response(['access_token'=>'jwt']),'*/payment/pay-token'=>$http->response($bad+['code'=>100,'status'=>'SUCCESS']+self::SESSION)]);
            self::assertFalse((new CinetPayCollectionClient($http,'sk_live_synthetic','example-only',true))->confirmsPayment(self::SESSION,self::SESSION));
        }
    }
    public function test_redirect_cannot_escape_host(): void
    {
        $this->http->fake(['*/oauth/login'=>$this->http->response(['access_token'=>'jwt']),'*/payment'=>$this->http->response(['payment_url'=>'https://example.org/fake']+self::SESSION)]);
        $this->expectException(RuntimeException::class);
        $this->init();
    }
}
