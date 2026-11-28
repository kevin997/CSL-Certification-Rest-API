<?php

namespace App\Listeners;

use App\Events\MetaSalesFormCompleted;
use App\Services\MetaConversionsService;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

class SendMetaSalesFormCompleted implements ShouldQueueAfterCommit
{
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 180, 600, 1800];

    public function handle(MetaSalesFormCompleted $event): void
    {
        app(MetaConversionsService::class)->formCompleted($event->submission, $event->createdLearnerAccount);
    }
}
