<?php

namespace App\Jobs;

use App\Mail\MarketingCampaignMail;
use App\Models\EmailSuppression;
use App\Models\User;
use App\Services\Mail\PlatformCampaignTransport;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class DeliverMarketingCampaignEmail implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public function __construct(
        public int $campaignId,
        public int $userId,
        public string $subject,
        public string $html,
    ) {
        $this->onQueue(PlatformCampaignTransport::QUEUE)->onConnection(PlatformCampaignTransport::connection());
    }

    public function handle(): void
    {
        if (! PlatformCampaignTransport::enabled()
            || $this->queue !== PlatformCampaignTransport::QUEUE
            || $this->connection !== PlatformCampaignTransport::connection()) {
            return;
        }

        $user = User::query()->whereKey($this->userId)
            ->whereHas('ownedEnvironments')
            ->whereNotNull('email_verified_at')
            ->where('marketing_opt_in', true)
            ->first();

        if (! $user || ! filter_var($user->email, FILTER_VALIDATE_EMAIL) || EmailSuppression::isSuppressed($user->email)) {
            return;
        }

        // Reserve once before touching SMTP. An interrupted/failed attempt is
        // intentionally not replayed: delivery could already have happened.
        $claimed = DB::table('platform_campaign_email_attempts')->insertOrIgnore([
            'campaign_id' => $this->campaignId,
            'user_id' => $this->userId,
            'claimed_at' => now(),
        ]);

        if ($claimed !== 1) {
            return;
        }

        Mail::mailer(PlatformCampaignTransport::MAILER)->sendNow((new MarketingCampaignMail($this->subject, $this->html, $user))->to($user->email));
    }
}
