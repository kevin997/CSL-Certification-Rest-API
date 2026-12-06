<?php

namespace Tests\Feature\Api;

use App\Models\Environment;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InstructorOrderPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_status_and_date_are_applied_before_stable_pagination(): void
    {
        $owner = User::factory()->create();
        $space = Environment::factory()->create(['owner_id' => $owner->id]);
        $other = Environment::factory()->create();
        $buyer = User::factory()->create();
        $insert = function (Environment $environment, string $ref, string $status, string $date) use ($buyer): Order {
            return Order::withoutGlobalScopes()->forceCreate([
                'environment_id' => $environment->id,
                'user_id' => $buyer->id,
                'order_number' => $ref,
                'type' => Order::TYPE_STOREFRONT,
                'status' => $status,
                'total_amount' => 1200,
                'currency' => 'XAF',
                'created_at' => $date,
            ]);
        };
        $first = $insert($space, 'FIXTURE-A', 'completed', '2026-11-05 12:00:00');
        $second = $insert($space, 'FIXTURE-B', 'completed', '2026-11-05 12:00:00');
        $insert($space, 'FIXTURE-PENDING', 'pending', '2026-11-05 12:00:00');
        $insert($space, 'UNMATCHED', 'completed', '2026-11-05 12:00:00');
        $insert($space, 'FIXTURE-OLD', 'completed', '2026-10-04 12:00:00');
        $insert($other, 'FIXTURE-OTHER', 'completed', '2026-11-05 12:00:00');

        Sanctum::actingAs($owner);
        $headers = ['X-Frontend-Domain' => $space->primary_domain];
        $query = '/api/orders?search=FIXTURE&status=completed&from_date=2026-11-05&to_date=2026-11-05&per_page=1';
        $this->getJson($query.'&page=1', $headers)->assertOk()
            ->assertJsonPath('data.total', 2)->assertJsonPath('data.data.0.id', $second->id);
        $this->getJson($query.'&page=2', $headers)->assertOk()
            ->assertJsonPath('data.current_page', 2)->assertJsonPath('data.data.0.id', $first->id);
    }
}
