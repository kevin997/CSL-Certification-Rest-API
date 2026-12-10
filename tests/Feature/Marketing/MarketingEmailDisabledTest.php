<?php

namespace Tests\Feature\Marketing;

use App\Jobs\DeliverMarketingCampaignEmail;
use App\Mail\MarketingCampaignMail;
use App\Models\EmailSuppression;
use App\Mail\WelcomeToEnvironment;
use App\Models\Environment;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Models\User;
use App\Services\Mail\PlatformCampaignTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Marketing email is off by default: the transactional mailbox (Hostinger,
 * 100/day) must not be consumed by campaigns, digests or retention. WhatsApp
 * remains the marketing/retention channel. Transactional emails (welcome,
 * password setup, receipts...) must keep working.
 */
class MarketingEmailDisabledTest extends TestCase
{
    use RefreshDatabase;

    public function test_marketing_email_is_disabled_by_default(): void
    {
        $this->assertFalse((bool) config('marketing.email_enabled'));
        $this->assertFalse((bool) config('marketing.campaign_email_enabled'));
        $this->assertFalse((bool) config('marketing.push_enabled'));
    }

    public function test_email_campaigns_are_paused_while_marketing_email_is_disabled(): void
    {
        $message = MarketingMessage::create([
            'channel' => MarketingMessage::CHANNEL_EMAIL,
            'title' => 'Paused campaign',
            'body' => 'Body',
            'email_subject' => 'Paused campaign',
            'email_html' => '<p>Body</p>',
            'hash' => Str::random(40),
            'status' => MarketingMessage::STATUS_PENDING,
        ]);

        Mail::fake();

        $this->artisan('kursa:send-email-campaign')->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertSame(MarketingMessage::STATUS_PENDING, $message->fresh()->status);
    }

    public function test_email_campaigns_send_again_when_the_flag_is_enabled(): void
    {
        $this->configureIsolatedCampaign();

        $owner = User::factory()->create([
            'email_verified_at' => now(),
            'marketing_opt_in' => true,
        ]);
        Environment::factory()->create(['owner_id' => $owner->id]);

        MarketingMessage::create([
            'channel' => MarketingMessage::CHANNEL_EMAIL,
            'title' => 'Enabled campaign',
            'body' => 'Body',
            'email_subject' => 'Enabled campaign',
            'email_html' => '<p>Body</p>',
            'hash' => Str::random(40),
            'status' => MarketingMessage::STATUS_PENDING,
        ]);

        Queue::fake();

        $this->artisan('kursa:send-email-campaign')->assertSuccessful();

        Queue::assertPushedOn(PlatformCampaignTransport::QUEUE, DeliverMarketingCampaignEmail::class,
            fn ($job) => $job->userId === $owner->id && $job->connection === 'database');
    }

    public function test_campaign_limit_can_only_be_used_in_dry_run(): void
    {
        $this->configureIsolatedCampaign();
        $owner = User::factory()->create(['email_verified_at' => now(), 'marketing_opt_in' => true]);
        Environment::factory()->create(['owner_id' => $owner->id]);

        $campaign = MarketingMessage::create([
            'channel' => MarketingMessage::CHANNEL_EMAIL,
            'title' => 'Limited campaign',
            'body' => 'Body',
            'email_subject' => 'Limited campaign',
            'email_html' => '<p>Body</p>',
            'hash' => Str::random(40),
            'status' => MarketingMessage::STATUS_PENDING,
        ]);
        Queue::fake();

        $this->artisan('kursa:send-email-campaign', ['--limit' => '1'])->assertExitCode(1);
        $this->artisan('kursa:send-email-campaign', ['--limit' => '1', '--dry-run' => true])
            ->expectsOutput("[dry-run] Would send campaign #{$campaign->id} (Limited campaign) to 1 recipient(s).")
            ->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame(MarketingMessage::STATUS_PENDING, $campaign->fresh()->status);
        $this->assertNull($campaign->fresh()->sent_at);
    }

    public function test_campaign_worker_rechecks_consent_and_claims_each_recipient_only_once(): void
    {
        $this->configureIsolatedCampaign();
        $owner = User::factory()->create(['email_verified_at' => now(), 'marketing_opt_in' => true]);
        Environment::factory()->create(['owner_id' => $owner->id]);

        Mail::fake();
        $job = new DeliverMarketingCampaignEmail(42, $owner->id, 'Campaign', '<p>Body</p>');
        $owner->forceFill(['marketing_opt_in' => false])->save();
        $job->handle();
        Mail::assertNothingOutgoing();
        $this->assertDatabaseCount('platform_campaign_email_attempts', 0);

        $owner->forceFill(['marketing_opt_in' => true])->save();
        $job->handle();
        $job->handle();

        Mail::assertSentCount(1);
        Mail::assertSent(MarketingCampaignMail::class, fn ($mail) => $mail->envelope()->from->address === 'learn@example.test');
        $this->assertDatabaseCount('platform_campaign_email_attempts', 1);
    }

    public function test_legacy_job_and_suppressed_recipient_are_not_sent(): void
    {
        $this->configureIsolatedCampaign();
        $owner = User::factory()->create(['email_verified_at' => now(), 'marketing_opt_in' => true]);
        Environment::factory()->create(['owner_id' => $owner->id]);
        Mail::fake();

        (new DeliverMarketingCampaignEmail(42, $owner->id, 'Campaign', '<p>Body</p>'))->onQueue('default')->handle();
        EmailSuppression::recordHardBounce($owner->email, '5.1.1', null, 'fixture', now());
        (new DeliverMarketingCampaignEmail(42, $owner->id, 'Campaign', '<p>Body</p>'))->handle();

        Mail::assertNothingOutgoing();
        $this->assertDatabaseCount('platform_campaign_email_attempts', 0);
    }

    public function test_unsafe_transport_settings_do_not_enable_campaigns(): void
    {
        $this->configureIsolatedCampaign();
        $this->assertTrue(PlatformCampaignTransport::enabled());
        foreach ([
            'marketing.campaign_queue_connection' => 'sync',
            'marketing.campaign_from_address' => config('mail.from.address'),
            'mail.default' => PlatformCampaignTransport::MAILER,
            'mail.mailers.olkoo_marketing.password' => null,
            'queue.connections.database.queue' => PlatformCampaignTransport::QUEUE,
        ] as $setting => $value) {
            $previous = config($setting);
            config([$setting => $value]);
            $this->assertFalse(PlatformCampaignTransport::enabled(), $setting);
            config([$setting => $previous]);
        }
    }

    public function test_one_click_header_targets_a_signed_idempotent_post(): void
    {
        $owner = User::factory()->create(['marketing_opt_in' => true]);
        URL::forceScheme('https');
        $mail = new MarketingCampaignMail('Campaign', '<p>Body</p>', $owner);
        $headers = $mail->headers()->text;
        $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
        $url = substr($headers['List-Unsubscribe'], 1, -1);
        $this->assertStringStartsWith('https://', $url);
        $this->get($url)->assertStatus(405);
        $this->assertTrue((bool) $owner->fresh()->marketing_opt_in);
        $this->post($url, [])->assertStatus(400);
        $this->post($url.'&bad=1', ['List-Unsubscribe' => 'One-Click'])->assertForbidden();
        $this->assertTrue((bool) $owner->fresh()->marketing_opt_in);
        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertNoContent()->assertHeader('Cache-Control', 'no-store, private');
        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertNoContent();
        $this->assertFalse((bool) $owner->fresh()->marketing_opt_in);

        $expired = URL::temporarySignedRoute('marketing.unsubscribe.one-click', now()->subMinute(), ['user' => $owner->id]);
        $this->post($expired, ['List-Unsubscribe' => 'One-Click'])->assertForbidden();
    }

    private function configureIsolatedCampaign(): void
    {
        URL::forceScheme('https');
        config([
            'marketing.email_enabled' => false,
            'marketing.campaign_email_enabled' => true,
            'marketing.campaign_from_address' => 'learn@example.test',
            'marketing.campaign_mailer' => PlatformCampaignTransport::MAILER,
            'marketing.campaign_queue_connection' => 'database',
            'mail.mailers.olkoo_marketing' => [
                'transport' => 'smtp', 'scheme' => 'smtps', 'host' => 'relay.example.test',
                'username' => 'fixture', 'password' => 'fixture-only',
            ],
        ]);
    }

    public function test_weekly_digests_are_skipped_while_marketing_email_is_disabled(): void
    {
        $this->configureIsolatedCampaign();
        $owner = User::factory()->create();
        Environment::factory()->create(['owner_id' => $owner->id, 'is_active' => true]);

        Mail::fake();

        $this->artisan('engagement:learner-digest')->assertSuccessful();
        $this->artisan('engagement:instructor-digest')->assertSuccessful();

        Mail::assertNothingQueued();
    }

    public function test_password_setup_email_still_sends_while_marketing_email_is_disabled(): void
    {
        $environment = Environment::factory()->create([
            'owner_id' => User::factory()->create()->id,
            'primary_domain' => 'password-setup.example.test',
            'domain_verified_at' => now(),
        ]);

        $learner = User::factory()->create(['email' => 'paid-learner@example.test']);

        Order::withoutGlobalScopes()->create([
            'user_id' => $learner->id,
            'environment_id' => $environment->id,
            'order_number' => 'ORD-'.Str::upper(Str::random(8)),
            'type' => Order::TYPE_SALES_FORM,
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 6,
            'currency' => 'USD',
        ]);

        Mail::fake();

        $this->artisan('users:send-password-setup-link', ['email' => $learner->email])
            ->assertSuccessful();

        Mail::assertSent(WelcomeToEnvironment::class, function (WelcomeToEnvironment $mail) use ($learner) {
            return $mail->hasTo($learner->email)
                && is_string($mail->passwordSetupUrl)
                && $mail->passwordSetupUrl !== '';
        });
    }
}
