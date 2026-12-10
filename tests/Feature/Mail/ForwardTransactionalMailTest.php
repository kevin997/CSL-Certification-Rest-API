<?php

namespace Tests\Feature\Mail;

use App\Events\OrderCompleted;
use App\Events\UserCreatedDuringCheckout;
use App\Listeners\CreateEnvironmentUserListener;
use App\Listeners\SendOrderConfirmationEmail;
use App\Mail\OrderConfirmation;
use App\Models\Environment;
use App\Models\EmailSuppression;
use App\Models\Order;
use App\Models\User;
use App\Services\Mail\ForwardTransactionalMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ForwardTransactionalMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_opted_in_order_has_one_durable_snapshot_and_retries_identically_without_falling_back(): void
    {
        Mail::fake();
        Http::fakeSequence('https://relay.example.test/email')
            ->pushStatus(503)->push(['ErrorCode' => 0, 'MessageID' => '345c7e44-860c-43e2-8005-36d1d337fd62'], 202);
        Http::preventStrayRequests();
        $this->withRelay(function (): void {
            $user = User::factory()->create();
            $space = $this->space($user);
            $order = $this->order($user, $space);
            $listener = new SendOrderConfirmationEmail;
            $listener->handle(new OrderCompleted($order));
            $listener->handle(new OrderCompleted($order));

            $this->assertDatabaseCount('forward_transactional_mail', 1);
            $this->assertStringNotContainsString('billing@example.test', $this->row()->payload);
            $relay = app(ForwardTransactionalMail::class);
            $relay->drain();
            $this->assertSame('pending', $this->row()->status);

            $this->travel(3)->minutes();
            $relay->drain();
            $requests = Http::recorded();
            $this->assertCount(2, $requests);
            $this->assertSame($requests[0][0]->data(), $requests[1][0]->data());
            $this->assertSame($requests[0][0]->header('Idempotency-Key'), $requests[1][0]->header('Idempotency-Key'));
            $this->assertSame('billing@example.test', $requests[1][0]['To']);
            $this->assertSame('accepted', $this->row()->status);
            $this->assertNull($this->row()->payload);
            config(['olkoo_forward_mail.spaces' => []]);
            $listener->handle(new OrderCompleted($order));
            Mail::assertNothingOutgoing();
        });
    }

    public function test_paused_rows_do_not_block_the_active_batch_and_still_expire(): void
    {
        Mail::fake();
        Http::fake(['https://relay.example.test/email' => Http::response(
            ['ErrorCode' => 0, 'MessageID' => '345c7e44-860c-43e2-8005-36d1d337fd62'], 202
        )]);
        Http::preventStrayRequests();
        $this->withRelay(function (): void {
            $owner = User::factory()->create();
            $paused = $this->space($owner);
            $active = Environment::factory()->create([
                'owner_id' => $owner->id, 'is_active' => true,
                'primary_domain' => 'active-training.example.test', 'domain_verified_at' => now(),
            ]);
            $table = DB::table('forward_transactional_mail');
            for ($id = 1; $id <= 10; $id++) {
                $table->insert([
                    'environment_id' => $paused->id, 'kind' => 'order', 'subject_id' => $id,
                    'event_key' => (string) Str::uuid(), 'status' => 'pending', 'payload' => 'paused',
                    'retry_at' => now()->subSecond(), 'expires_at' => now()->addMinute(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            config(['olkoo_forward_mail.spaces' => [(string) $active->id, '0'.$paused->id, $paused->id.'x']]);

            $order = $this->order($owner, $active);
            $listener = new SendOrderConfirmationEmail;
            $listener->handle(new OrderCompleted($order));
            $relay = app(ForwardTransactionalMail::class);
            $relay->drain();
            $relay->drain();

            Http::assertSentCount(1);
            $this->assertDatabaseHas('forward_transactional_mail', [
                'environment_id' => $active->id, 'status' => 'accepted',
            ]);
            $pausedRows = (clone $table)->where('environment_id', $paused->id);
            $this->assertSame(10, (clone $pausedRows)->where('status', 'pending')->where('payload', 'paused')->count());

            config(['olkoo_forward_mail.spaces' => []]);
            $listener->handle(new OrderCompleted($order));
            $this->travel(2)->minutes();
            $relay->drain();

            $this->assertSame(10, (clone $pausedRows)->where('status', 'expired')->whereNull('payload')->count());
            Http::assertSentCount(1);
            Mail::assertNothingOutgoing();
        });
    }

    public function test_native_email_remains_available_for_spaces_not_enrolled(): void
    {
        Mail::fake();
        Http::fake();
        $user = User::factory()->create();
        $space = $this->space($user);
        config(['olkoo_forward_mail.spaces' => []]);

        (new SendOrderConfirmationEmail)->handle(new OrderCompleted($this->order($user, $space)));

        Mail::assertQueued(OrderConfirmation::class);
        Http::assertNothingSent();
        $this->assertDatabaseCount('forward_transactional_mail', 0);
    }

    public function test_checkout_never_replaces_an_existing_valid_reset_token(): void
    {
        Mail::fake();
        Http::fake();
        $user = User::factory()->create();
        $space = $this->space(User::factory()->create());
        $existing = Password::broker()->createToken($user);

        (new CreateEnvironmentUserListener)->handle(new UserCreatedDuringCheckout($user, $space, true, true));

        $this->assertTrue(Password::broker()->tokenExists($user, $existing));
        $this->assertDatabaseHas('environment_user', ['environment_id' => $space->id, 'user_id' => $user->id]);
        $this->assertDatabaseCount('forward_transactional_mail', 0);
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_checkout_with_no_live_token_stages_one_working_link_to_the_account_email(): void
    {
        Mail::fake();
        Http::fake(['https://relay.example.test/email' => Http::response(
            ['ErrorCode' => 0, 'MessageID' => '345c7e44-860c-43e2-8005-36d1d337fd62'], 202
        )]);
        Http::preventStrayRequests();
        $this->withRelay(function (): void {
            $user = User::factory()->create(['whatsapp_number' => null]);
            $space = $this->space(User::factory()->create());
            $listener = new CreateEnvironmentUserListener;
            $event = new UserCreatedDuringCheckout($user, $space, true, true);
            $listener->handle($event);
            $listener->handle($event);
            $this->assertDatabaseCount('forward_transactional_mail', 1);

            $short = DB::table('short_links')->where('environment_id', $space->id)->first();
            parse_str(parse_url($short->url, PHP_URL_QUERY), $query);
            $this->assertTrue(Password::broker()->tokenExists($user, $query['token']));
            $this->assertSame((string) $space->id, $query['environment_id']);
            $this->assertSame($user->email, $query['email']);
            $this->assertSame('learner-setup', $query['flow']);
            $this->assertStringNotContainsString($query['token'], $this->row()->payload);

            app(ForwardTransactionalMail::class)->drain();

            Http::assertSent(static fn ($request) => $request['To'] === $user->email
                && str_contains($request['HtmlBody'], 'https://training.example.test/p/'.$short->code));
            Http::assertSentCount(1);
            Mail::assertNothingOutgoing();
            $this->assertSame('accepted', $this->row()->status);
        });
    }

    public function test_changed_recipient_prevents_delivery_of_encrypted_order_snapshot(): void
    {
        Mail::fake();
        Http::fake();
        $user = User::factory()->create();
        $space = $this->space($user);
        $order = $this->order($user, $space);
        (new SendOrderConfirmationEmail)->handle(new OrderCompleted($order));
        $order->update(['billing_email' => 'replacement@example.test']);

        app(ForwardTransactionalMail::class)->drain();

        Http::assertNothingSent();
        $this->assertSame('cancelled', $this->row()->status);
        $this->assertNull($this->row()->payload);
    }

    public function test_existing_hard_bounce_keeps_only_a_dedup_tombstone_without_delivery(): void
    {
        Mail::fake();
        Http::fake();
        $user = User::factory()->create();
        $space = $this->space($user);
        $order = $this->order($user, $space);
        EmailSuppression::recordHardBounce('Billing@Example.Test', '5.1.1', null, 'fixture', now());
        $listener = new SendOrderConfirmationEmail;
        $listener->handle(new OrderCompleted($order));

        $this->assertSame('suppressed', $this->row()->status);
        $this->assertNull($this->row()->payload);

        EmailSuppression::query()->delete();
        config(['olkoo_forward_mail.spaces' => []]);
        $listener->handle(new OrderCompleted($order));
        app(ForwardTransactionalMail::class)->drain();
        $this->assertDatabaseCount('forward_transactional_mail', 1);
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_hard_bounce_added_after_checkout_prevents_relay_submission(): void
    {
        Mail::fake();
        Http::fake();
        $user = User::factory()->create();
        $space = $this->space($user);
        (new SendOrderConfirmationEmail)->handle(new OrderCompleted($this->order($user, $space)));
        $this->assertSame('pending', $this->row()->status);
        EmailSuppression::recordHardBounce('billing@example.test', '5.1.1', null, 'fixture', now());

        app(ForwardTransactionalMail::class)->drain();

        $this->assertSame('suppressed', $this->row()->status);
        $this->assertNull($this->row()->payload);
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    private function row(): object
    {
        return DB::table('forward_transactional_mail')->first();
    }

    private function space(User $owner): Environment
    {
        $space = Environment::factory()->create([
            'owner_id' => $owner->id, 'is_active' => true,
            'primary_domain' => 'training.example.test', 'domain_verified_at' => now(),
        ]);
        config(['olkoo_forward_mail.spaces' => [(string) $space->id],
            'olkoo_forward_mail.starts_at' => '2020-01-01T00:00:00Z']);

        return $space;
    }

    private function order(User $user, Environment $space): Order
    {
        return Order::withoutGlobalScopes()->create([
            'user_id' => $user->id, 'environment_id' => $space->id, 'order_number' => 'FIXTURE-MAIL-1',
            'type' => Order::TYPE_SALES_FORM, 'status' => Order::STATUS_COMPLETED,
            'total_amount' => 10, 'currency' => 'USD', 'billing_email' => 'billing@example.test',
        ]);
    }

    private function withRelay(callable $test): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fixture-bearer-');
        try {
            file_put_contents($file, str_repeat('Z', 48));
            config(['olkoo_mail.endpoint' => 'https://relay.example.test/email',
                'olkoo_mail.ca_file' => $file, 'olkoo_mail.token_file' => $file]);
            $test();
        } finally {
            unlink($file);
        }
    }
}
