<?php

namespace App\Providers;

use App\Services\Mail\PlatformCampaignTransport;
use Illuminate\Support\ServiceProvider;

final class PlatformCampaignMailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Register only the dedicated campaign mailer; leave legacy SMTP unchanged.
        $config = $this->app->make('config');
        $config->set('mail.mailers.'.PlatformCampaignTransport::MAILER, $config->get('marketing.campaign_smtp'));
    }
}
