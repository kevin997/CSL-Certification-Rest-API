<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\PlatformCampaignMailServiceProvider::class,
    App\Providers\AuthServiceProvider::class,
    App\Providers\FortifyServiceProvider::class,
    App\Providers\JetstreamServiceProvider::class,
    Mailjet\LaravelMailjet\MailjetServiceProvider::class,
];
