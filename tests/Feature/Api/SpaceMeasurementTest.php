<?php

namespace Tests\Feature\Api;

use App\Models\Environment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SpaceMeasurementTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/api/measurement-destinations';

    private function space(string $domain): Environment
    {
        return Environment::factory()->create(['primary_domain' => $domain, 'domain_verified_at' => now()]);
    }

    public function test_owner_can_save_multiple_drafts_and_rotate_a_write_only_encrypted_token(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $space = $this->space('one.example.test');
        $headers = ['X-Frontend-Domain' => $space->primary_domain];
        Sanctum::actingAs(User::findOrFail($space->owner_id));
        $settings = ['provider' => 'meta', 'destination_id' => '12345678901', 'name' => 'Sales', 'events' => ['Lead', 'Purchase'], 'access_token' => 'synthetic-secret-01234567'];
        $first = $this->postJson(self::ROUTE, $settings, $headers)->assertCreated()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.has_token', true)
            ->assertJsonMissingPath('data.access_token')->json('data.id');
        $stored = DB::table('measurement_destinations')->where('id', $first)->value('access_token');
        $this->assertNotSame($settings['access_token'], $stored);
        $this->assertSame($settings['access_token'], Crypt::decryptString($stored));
        $this->postJson(self::ROUTE, $settings, $headers)->assertUnprocessable();
        $this->postJson(self::ROUTE, array_replace($settings, ['destination_id' => '12345678902']), $headers)->assertCreated();
        $this->getJson(self::ROUTE, $headers)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonMissingPath('data.0.access_token')->assertHeader('Cache-Control', 'no-store, private');
        $this->patchJson(self::ROUTE.'/'.$first, ['name' => 'New name', 'events' => ['Purchase']], $headers)
            ->assertOk()->assertJsonPath('data.events', ['Purchase']);
        $this->assertSame($stored, DB::table('measurement_destinations')->where('id', $first)->value('access_token'));
        $this->patchJson(self::ROUTE.'/'.$first, ['access_token' => 'replacement-secret-12345'], $headers)
            ->assertOk()->assertJsonMissingPath('data.access_token');
        $this->assertSame('replacement-secret-12345', Crypt::decryptString(DB::table('measurement_destinations')->where('id', $first)->value('access_token')));
        $this->deleteJson(self::ROUTE.'/'.$first, [], $headers)->assertNoContent();
        $this->getJson(self::ROUTE, $headers)->assertOk()->assertJsonCount(1, 'data');
        Http::assertNothingSent();
    }

    public function test_only_owner_of_resolved_space_can_manage_its_drafts(): void
    {
        $a = $this->space('one.example.test');
        $b = $this->space('two.example.test');
        $ha = ['X-Frontend-Domain' => $a->primary_domain];
        $hb = ['X-Frontend-Domain' => $b->primary_domain];
        $this->getJson(self::ROUTE, $ha)->assertUnauthorized();
        Sanctum::actingAs(User::findOrFail($a->owner_id));
        $data = ['provider' => 'meta', 'destination_id' => '12345678901', 'name' => 'Sales', 'events' => ['Lead'], 'access_token' => 'synthetic-secret-01234567'];
        $id = $this->postJson(self::ROUTE, $data, $ha)->assertCreated()->json('data.id');
        $this->getJson(self::ROUTE, $hb)->assertForbidden();
        Sanctum::actingAs(User::findOrFail($b->owner_id));
        $this->getJson(self::ROUTE, $hb)->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson(self::ROUTE.'/'.$id, ['name' => 'Wrong space'], $hb)->assertNotFound();
        $this->deleteJson(self::ROUTE.'/'.$id, [], $hb)->assertNotFound();
        $this->postJson(self::ROUTE, $data + ['environment_id' => $a->id], $hb)->assertUnprocessable();
        $this->postJson(self::ROUTE, $data + ['enabled' => true], $hb)->assertUnprocessable();
        $this->postJson(self::ROUTE, array_replace($data, ['events' => ['ArbitraryEvent']]), $hb)->assertUnprocessable();
    }
}
