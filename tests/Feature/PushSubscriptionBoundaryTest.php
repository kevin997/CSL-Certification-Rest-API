<?php

namespace Tests\Feature;

use App\Models\Environment;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PushSubscriptionBoundaryTest extends TestCase
{
    public function test_subscription_is_explicit_and_bound_to_its_training_space(): void
    {
        self::assertSame('sqlite', config('database.default'));
        self::assertSame(':memory:', config('database.connections.sqlite.database'));
        self::assertSame(0, Artisan::call('migrate:fresh', ['--force'=>true]));
        Http::preventStrayRequests();
        $owner = User::factory()->create();
        $instructor = User::factory()->create();
        $a = Environment::factory()->create(['owner_id'=>$owner->id,'primary_domain'=>'push-a.csl-brands.com','domain_verified_at'=>now(),'is_active'=>true]);
        $b = Environment::factory()->create(['owner_id'=>$owner->id,'primary_domain'=>'push-b.csl-brands.com','domain_verified_at'=>now(),'is_active'=>true]);
        DB::table('environment_user')->insert(['environment_id'=>$a->id,'user_id'=>$instructor->id,'role'=>'instructor']);
        $this->withSession(['current_environment_id'=>$a->id]);
        Sanctum::actingAs($instructor);
        $url = 'https://push-a.csl-brands.com/api/environments/'.$a->id.'/push-subscriptions';
        $data = ['endpoint'=>'https://fcm.googleapis.com/send/browser-fixture','keys'=>['p256dh'=>'fixture','auth'=>'fixture']];
        $this->postJson('https://push-a.csl-brands.com/api/environments/'.$b->id.'/push-subscriptions',$data)->assertNotFound();
        $this->postJson($url,['endpoint'=>'https://push.example.test/fixture'] + $data)->assertUnprocessable();
        $this->assertDatabaseCount('push_subscriptions', 0);
        $this->postJson($url,$data)->assertOk();
        $this->assertDatabaseHas('push_subscriptions',['environment_id'=>$a->id,'user_id'=>$instructor->id]);
        Sanctum::actingAs($owner);
        $this->postJson($url,$data)->assertConflict()->assertJsonPath('code','push_device_already_assigned');
        $this->assertDatabaseCount('push_subscriptions', 1);
        Sanctum::actingAs($instructor);
        $this->deleteJson($url,['endpoint'=>$data['endpoint']])->assertOk();
        $this->assertDatabaseCount('push_subscriptions', 0);
        $this->app->instance('env', 'production');
        $this->postJson('https://push-a.csl-brands.com/api/notifications/test-broadcast', ['environment_id'=>$a->id])->assertNotFound();
    }
}
