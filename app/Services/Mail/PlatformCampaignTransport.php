<?php

namespace App\Services\Mail;

use Illuminate\Support\Facades\URL;

final class PlatformCampaignTransport
{
    public const MAILER = 'olkoo_marketing';

    public const QUEUE = 'olkoo-marketing-campaigns';

    public static function connection(): ?string
    {
        $connection = config('marketing.campaign_queue_connection');
        if (! is_string($connection) || $connection === '') {
            return null;
        }
        $options = config('queue.connections.'.$connection);
        if (! is_array($options) || ! in_array($options['driver'] ?? null, ['database', 'redis', 'sqs', 'beanstalkd'], true)) {
            return null;
        }

        $default = config('queue.default');
        if (($options['queue'] ?? null) === self::QUEUE
            || config("queue.connections.{$default}.queue") === self::QUEUE) {
            return null;
        }

        return $connection;
    }

    public static function enabled(): bool
    {
        if (! config('marketing.campaign_email_enabled')
            || config('marketing.campaign_mailer') !== self::MAILER
            || config('mail.default') === self::MAILER
            || self::connection() === null
            || ! str_starts_with(URL::to('/'), 'https://')) {
            return false;
        }

        $sender = config('marketing.campaign_from_address');
        $smtp = config('mail.mailers.'.self::MAILER);

        return is_string($sender) && filter_var($sender, FILTER_VALIDATE_EMAIL) !== false
            && strcasecmp($sender, (string) config('mail.from.address')) !== 0
            && is_array($smtp) && ($smtp['transport'] ?? null) === 'smtp'
            && ($smtp['scheme'] ?? null) === 'smtps'
            && filled($smtp['host'] ?? null)
            && filled($smtp['username'] ?? null) && filled($smtp['password'] ?? null);
    }
}
