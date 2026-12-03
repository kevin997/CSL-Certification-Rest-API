<?php

namespace Tests\Unit\Services;

use App\Services\Payments\OlkooPay\MerchantReservationTransport;
use App\Services\Payments\OlkooPay\ReserveTrainingOrder;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use UnexpectedValueException;

class ReserveTrainingOrderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.olkoo_reservation_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'olkoo-pay.merchants' => [15 => 'merchant-15', 16 => 'merchant-16'],
        ]);
        DB::setDefaultConnection('olkoo_reservation_test');

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('environment_id');
            $table->string('type');
            $table->string('status');
            $table->string('currency');
            $table->decimal('total_amount', 10, 2);
            $table->string('payment_method')->nullable();
            $table->string('payment_id')->nullable();
            $table->softDeletes();
        });
    }

    public function test_exact_amount_and_identity_are_stable_without_updating_order(): void
    {
        $this->insertOrder();
        $reference = '9f5b3a53-880c-4469-a6d9-bd0ae145960a';
        $transport = $this->createMock(MerchantReservationTransport::class);
        $transport->expects($this->exactly(2))->method('reserve')
            ->with(15, 'merchant-15', '51', 500, 'XAF')->willReturn($reference);
        $service = new ReserveTrainingOrder($transport);

        $this->assertSame($reference, $service->reserve(15, 51));
        $this->assertSame($reference, $service->reserve(15, 51));
        $this->assertSame('pending', DB::table('orders')->where('id', 51)->value('status'));
        $this->assertNull(DB::table('orders')->where('id', 51)->value('payment_id'));
    }

    #[DataProvider('unpayableOrders')]
    public function test_unpayable_orders_do_not_reach_transport(int $environment, array $override, string $exception): void
    {
        $this->insertOrder($override);
        $transport = $this->createMock(MerchantReservationTransport::class);
        $transport->expects($this->never())->method('reserve');

        $this->expectException($exception);
        (new ReserveTrainingOrder($transport))->reserve($environment, 51);
    }

    public static function unpayableOrders(): array
    {
        return [
            'not opted in' => [17, ['environment_id' => 17], DomainException::class],
            'another space' => [16, [], ModelNotFoundException::class],
            'deleted' => [15, ['deleted_at' => '2026-12-03 04:00:00'], ModelNotFoundException::class],
            'paid' => [15, ['status' => 'completed'], DomainException::class],
            'processing' => [15, ['status' => 'processing'], DomainException::class],
            'another gateway' => [15, ['payment_method' => 'taramoney'], DomainException::class],
            'already bound' => [15, ['payment_id' => 'existing-reference'], DomainException::class],
            'platform subscription' => [15, ['type' => 'subscription_product'], DomainException::class],
            'USD' => [15, ['currency' => 'USD'], DomainException::class],
            'fractional XAF' => [15, ['total_amount' => '500.01'], DomainException::class],
            'zero' => [15, ['total_amount' => '0.00'], DomainException::class],
        ];
    }

    public function test_malformed_reference_is_rejected(): void
    {
        $this->insertOrder();
        $transport = $this->createMock(MerchantReservationTransport::class);
        $transport->expects($this->once())->method('reserve')->willReturn('invalid');

        $this->expectException(UnexpectedValueException::class);
        (new ReserveTrainingOrder($transport))->reserve(15, 51);
    }

    private function insertOrder(array $overrides = []): void
    {
        DB::table('orders')->insert(array_replace([
            'id' => 51, 'environment_id' => 15, 'type' => 'sales_form',
            'status' => 'pending', 'currency' => 'XAF', 'total_amount' => '500.00',
        ], $overrides));
    }
}
