<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\PaymentGateways\FlutterwaveCollectionClient;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FlutterwaveCollectionClientTest extends TestCase
{
    public function test_checkout_uses_exact_xaf_and_trusted_provider_host(): void
    {
        $http = new Factory;
        $http->preventStrayRequests();
        $url = 'https://checkout.flutterwave.com/v3/hosted/pay/flwlnk-example';
        $http->fake(['https://api.flutterwave.com/v3/payments' => $http->response(['status' => 'success', 'data' => ['link' => $url]])]);
        $this->assertSame($url, $this->client($http)->initialize('order-1', 2500, 'test@example.com', 'https://example.com/checkout'));
        $http->assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['amount'] === 2500 && $request['currency'] === 'XAF'
            && $request['payment_options'] === 'mobilemoneyxaf');
    }

    public function test_checkout_rejects_untrusted_redirect(): void
    {
        $http = new Factory;
        $http->preventStrayRequests();
        $http->fake(['https://api.flutterwave.com/v3/payments' => $http->response(['status' => 'success', 'data' => ['link' => 'https://checkout.flutterwave.com.example.com/pay']])]);
        $this->expectException(RuntimeException::class);
        $this->client($http)->initialize('order-1', 2500, 'test@example.com', 'https://example.com/checkout');
    }

    public function test_only_exact_confirmed_provider_receipt_passes(): void
    {
        $expected = ['id' => 123, 'status' => 'successful', 'tx_ref' => 'order-1', 'currency' => 'XAF', 'amount' => 2500];
        foreach ([[], ['id' => 124], ['status' => 'pending'], ['tx_ref' => 'other-order'], ['currency' => 'NGN'], ['amount' => 2499], ['amount' => 2501]] as $change) {
            $http = new Factory;
            $http->preventStrayRequests();
            $http->fake(['https://api.flutterwave.com/v3/transactions/123/verify' => $http->response(['status' => 'success', 'data' => $change + $expected])]);
            $this->assertSame($change === [], $this->client($http)->verifiedPayment('123', 'order-1', 2500));
        }
    }

    public function test_mode_mismatch_fails_closed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FlutterwaveCollectionClient(new Factory, 'FLWSECK_TEST-example', 'live');
    }

    private function client(Factory $http): FlutterwaveCollectionClient
    {
        return new FlutterwaveCollectionClient($http, 'FLWSECK_TEST-example', 'test');
    }
}
