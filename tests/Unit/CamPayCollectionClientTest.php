<?php

namespace Tests\Unit;

use App\Services\PaymentGateways\CamPayCollectionClient;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CamPayCollectionClientTest extends TestCase
{
    private const ID = 'bcedde9b-62a7-4421-96ac-2e6179552a1a';

    public function test_initiation_only_returns_reference_and_verification_checks_bound_receipt(): void
    {
        $http = new Factory;
        $http->preventStrayRequests();
        $http->fake([
            'https://demo.campay.net/api/collect/' => $http->response(['reference'=>self::ID]),
            'https://demo.campay.net/api/transaction/'.self::ID.'/' => $http->response($this->receipt()),
        ]);
        $client = new CamPayCollectionClient($http,'fake','sandbox');
        self::assertSame(self::ID,$client->initiate('k1',500,'237600000000'));
        self::assertTrue($client->isPaid(self::ID,'k1',500));
        $http->assertSent(fn($r) => $r->method()==='POST' && $r['currency']==='XAF' && $r['external_reference']==='k1' && $r->hasHeader('Authorization','Token fake'));
    }

    private function receipt(): array
    {
        return ['status'=>'SUCCESSFUL','currency'=>'XAF','amount'=>'500.00','external_reference'=>'k1','reference'=>self::ID];
    }

    public static function mismatches(): array
    {
        return [['currency','USD'],['amount','500.01'],['amount',true],['external_reference','k2'],['reference','different'],['status','unknown']];
    }

    #[DataProvider('mismatches')]
    public function test_mismatched_receipt_is_rejected(string $field,mixed $value): void
    {
        $http = new Factory;
        $http->preventStrayRequests();
        $http->fake(['*'=>$http->response(array_replace($this->receipt(),[$field=>$value]))]);
        $this->expectException(\RuntimeException::class);
        (new CamPayCollectionClient($http,'fake','live'))->isPaid(self::ID,'k1',500);
    }
}
