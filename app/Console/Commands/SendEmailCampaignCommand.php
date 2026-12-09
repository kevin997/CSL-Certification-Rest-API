<?php

namespace App\Console\Commands;

use App\Jobs\DeliverMarketingCampaignEmail;
use App\Models\MarketingMessage;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Sends the oldest pending email-campaign marketing message to opted-in
 * instructors (users owning at least one environment). Leaves the message
 * pending on failure so it retries on the next scheduled run.
 */
class SendEmailCampaignCommand extends Command
{
    protected $signature = 'kursa:send-email-campaign {--dry-run} {--limit=}';

    protected $description = 'Send the next pending email campaign to opted-in instructors';

    public function handle(): int
    {
        $mailer = config('marketing.campaign_mailer');
        if (! config('marketing.email_enabled') || ! is_string($mailer) || $mailer === ''
            || $mailer === config('mail.default') || ! is_array(config('mail.mailers.'.$mailer))) {
            $this->info('Marketing email is disabled — campaign emails are paused.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $limit = $this->option('limit');
        if (! $dryRun && $limit !== null) {
            $this->error('--limit requires --dry-run; no recipients were queued.');

            return self::FAILURE;
        }

        $message = MarketingMessage::nextFor(MarketingMessage::CHANNEL_EMAIL);

        if (! $message) {
            $this->info('No pending email campaign to send.');

            return self::SUCCESS;
        }

        $audience = User::query()
            ->whereHas('ownedEnvironments')
            ->whereNotNull('email_verified_at')
            ->where('marketing_opt_in', true)
            ->distinct();

        if ($dryRun) {
            $audienceCount = $audience->count();
            $count = $limit !== null ? min(max(0, (int) $limit), $audienceCount) : $audienceCount;
            $this->info("[dry-run] Would send campaign #{$message->id} ({$message->email_subject}) to {$count} recipient(s).");

            return self::SUCCESS;
        }

        $emailHtml = str_replace('{{cta_url}}', (string) config('services.retention.links.panel'), (string) $message->email_html);

        $sent = 0;

        try {
            $audience->chunkById(100, function ($users) use ($message, $emailHtml, &$sent) {
                foreach ($users as $user) {
                    DeliverMarketingCampaignEmail::dispatch($message->id, $user->id, (string) $message->email_subject, $emailHtml);
                    $sent++;
                }
            });

            $source = (array) ($message->source ?? []);
            $source['recipients_count'] = $sent;

            $message->forceFill([
                'status' => MarketingMessage::STATUS_SENT,
                'sent_at' => now(),
                'source' => $source,
            ])->save();

            $this->info("Queued campaign #{$message->id} ({$message->email_subject}) for {$sent} recipient(s).");
        } catch (\Throwable $e) {
            Log::error("SendEmailCampaignCommand: failed to send campaign #{$message->id}: {$e->getMessage()}");
            $this->error("Failed to send campaign #{$message->id} — left pending for retry.");
        }

        return self::SUCCESS;
    }
}
