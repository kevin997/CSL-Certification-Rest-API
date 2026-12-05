<?php

namespace Tests\Unit\PaymentGateways;

use App\Services\PaymentGateways\CinetPayCollectionClient;
use App\Services\PaymentGateways\CinetPayBoundCheckout;
use Illuminate\Http\Client\Factory;
use Illuminate\Encryption\Encrypter;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../../app/Services/PaymentGateways/CinetPayCollectionClient.php';
require_once __DIR__.'/../../../app/Services/PaymentGateways/CinetPayBoundCheckout.php';

final class CinetPayBoundCheckoutTest extends TestCase
{
    private const NOTICE = ['notify_token'=>'synthetic-notify','merchant_transaction_id'=>'space-2-order-4','transaction_id'=>'cp-882'];
    private const URL = 'https://secure.cinetpay.co/checkout/start';
    private function fixture(array $provider = []): array
    {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake([
            '*/oauth/login' => $http->response(['access_token'=>'synthetic-access']),
            '*/payment' => $http->response(self::NOTICE + ['payment_token'=>'synthetic-pay','payment_url'=>self::URL]),
            '*/payment/synthetic-pay' => $http->response($provider + self::NOTICE + ['code'=>100,'status'=>'SUCCESS']),
        ]);
        $key = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $checkout = new CinetPayBoundCheckout(new CinetPayCollectionClient($http,'sk_live_fixture','synthetic-pass',true), $key);
        $created = $checkout->start(2,3,4,5,500,'space-2-order-4','Course','a@example.org','Ada','Doe',
            'https://example.org/ok','https://example.org/cancel','https://example.org/notify');
        return [$checkout, $http, $created, $key];
    }

    public function test_exact_authenticated_initiation_is_bound_to_confirmed_receipt(): void
    {
        [$checkout, $http, $created] = $this->fixture();
        self::assertSame(self::URL,$created['payment_url']);
        self::assertStringNotContainsString('synthetic-notify', $created['sealed']);
        self::assertStringNotContainsString('synthetic-pay', $created['sealed']);
        $http->assertSent(fn($r) => $r->method()==='POST' && $r->url()==='https://api.cinetpay.co/v1/payment'
            && $r['amount']===500 && $r['currency']==='XAF' && $r['merchant_transaction_id']==='space-2-order-4');
        $proof=$checkout->verifiedReceipt(2,3,4,5,500,'space-2-order-4',$created['sealed'],self::NOTICE);
        self::assertSame('authenticated_checkout_initiation',$proof['amount_source']);
        self::assertSame('cp-882',$proof['provider_reference']);
        self::assertSame(500,$proof['amount']);
        self::assertSame('XAF',$proof['currency']);
        self::assertArrayNotHasKey('notify_token',$proof);
    }

    public function test_substitution_rotation_and_tampering_cannot_verify_or_contact_provider(): void
    {
        [$checkout, $http, $created, $key]=$this->fixture();
        $terms=[2,3,4,5,500,'space-2-order-4',$created['sealed'],self::NOTICE];
        foreach ([0=>1,1=>8,2=>9,3=>1,4=>499,5=>'wrong',6=>'invalid-ciphertext',7=>['notify_token'=>'incorrect']+self::NOTICE] as $idx=>$val) {
            $change=$terms;
            $change[$idx]=$val;
            self::assertNull($checkout->verifiedReceipt(...$change));
        }
        $other=new CinetPayBoundCheckout(new CinetPayCollectionClient($http,'sk_live_other','synthetic-pass',true),$key);
        self::assertNull($other->verifiedReceipt(...$terms));
        $http->assertSentCount(2);
    }
    public function test_contradictory_provider_evidence_or_failed_status_never_issues_receipt(): void
    {
        foreach ([['amount'=>499],['currency'=>'XOF'],['status'=>'PENDING'],['merchant_transaction_id'=>'wrong'],['transaction_id'=>'other']] as $evidence) {
            [$checkout, , $created]=$this->fixture($evidence);
            self::assertNull($checkout->verifiedReceipt(2,3,4,5,500,'space-2-order-4',$created['sealed'],self::NOTICE));
        }
    }
}
