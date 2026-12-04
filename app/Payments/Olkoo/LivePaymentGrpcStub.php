<?php

namespace App\Payments\Olkoo;

use App\Payments\Olkoo\Contract\LivePaymentRead;
use App\Payments\Olkoo\Contract\LiveLinkBinding;
use App\Payments\Olkoo\Contract\LiveLinkExchange;
use App\Payments\Olkoo\Contract\LivePaymentStart;
use App\Payments\Olkoo\Contract\LivePaymentStatus;
use Grpc\BaseStub;

final class LivePaymentGrpcStub extends BaseStub
{
    public function start(LivePaymentStart $payment, array $metadata, array $options): array
    {
        return $this->_simpleRequest('/olkoo.pay.merchant.v1.MerchantLivePayment/Start',
            $payment, [LivePaymentStatus::class, 'decode'], $metadata, $options)->wait();
    }

    public function read(LivePaymentRead $payment, array $metadata, array $options): array
    {
        return $this->_simpleRequest('/olkoo.pay.merchant.v1.MerchantLivePayment/Read',
            $payment, [LivePaymentStatus::class, 'decode'], $metadata, $options)->wait();
    }

    public function exchange(LiveLinkExchange $request): array
    {
        return $this->_simpleRequest('/olkoo.pay.merchant.v1.KursaMerchantConnection/Exchange',
            $request, [LiveLinkBinding::class, 'decode'], [], ['timeout' => 8000000])->wait();
    }
}
