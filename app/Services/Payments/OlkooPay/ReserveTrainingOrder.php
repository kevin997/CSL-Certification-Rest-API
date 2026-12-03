<?php

namespace App\Services\Payments\OlkooPay;

use App\Models\Order;
use App\Scopes\EnvironmentScope;
use DomainException;
use Illuminate\Support\Str;
use UnexpectedValueException;

final readonly class ReserveTrainingOrder
{
    public function __construct(private MerchantReservationTransport $transport) {}

    /**
     * Internal reservation only. Caller must already authorize checkout and
     * resolve the original space. No charge or payment status update happens here.
     */
    public function reserve(int $environmentId, int $orderId): string
    {
        $bindings = config('olkoo-pay.merchants', []);
        $merchantId = is_array($bindings) ? ($bindings[$environmentId] ?? null) : null;
        if ($environmentId < 1 || $orderId < 1 || ! is_string($merchantId) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_:.@-]{0,127}$/D', $merchantId)) {
            throw new DomainException('Olkoo Pay is not available for this space.');
        }

        // Explicit original-space rule; the soft-delete scope still applies.
        $order = Order::query()
            ->withoutGlobalScope(EnvironmentScope::class)
            ->where('environment_id', $environmentId)
            ->findOrFail($orderId);

        if ($order->status !== Order::STATUS_PENDING
            || ! in_array($order->type, [Order::TYPE_STOREFRONT, Order::TYPE_SALES_FORM], true)
            || filled($order->payment_id)
            || (filled($order->payment_method) && $order->payment_method !== 'olkoo_pay')) {
            throw new DomainException('This order cannot be reserved with Olkoo Pay.');
        }

        // Exact stored XAF total, never the float cast or the display estimate.
        $amount = (string) $order->getRawOriginal('total_amount');
        if ($order->currency !== 'XAF' || ! preg_match('/^([1-9][0-9]{0,7})(?:\.0{1,2})?$/D', $amount, $matches)) {
            throw new DomainException('Olkoo Pay requires a positive whole XAF total.');
        }

        $reference = $this->transport->reserve($environmentId, $merchantId, (string) $order->getKey(), (int) $matches[1], 'XAF');
        if (! Str::isUuid($reference)) {
            throw new UnexpectedValueException('Olkoo Pay returned an invalid reservation reference.');
        }

        return $reference;
    }
}
