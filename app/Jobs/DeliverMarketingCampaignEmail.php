<?php

namespace App\Jobs;

use App\Mail\MarketingCampaignMail;
use App\Models\User;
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
    ) {}

    public function handle(): void
    {
        $mailer = config('marketing.campaign_mailer');
        if (! config('marketing.email_enabled') || ! is_string($mailer) || $mailer === ''
            || $mailer === config('mail.default') || ! is_array(config('mail.mailers.'.$mailer))) {
            return;
        }

        $user = User::query()->whereKey($this->userId)
            ->whereHas('ownedEnvironments')
            ->whereNotNull('email_verified_at')
            ->where('marketing_opt_in', true)
            ->first();

        if (! $user) {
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

        Mail::mailer($mailer)->sendNow((new MarketingCampaignMail($this->subject, $this->html, $user))->to($user->email));
    }
}
