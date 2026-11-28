<?php

namespace App\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Retained to drain serialized pre-consent listener jobs during rollout.
 * No event type here: Laravel does not register it for new form submissions.
 */
class SendMetaRegistration implements ShouldQueue
{
    public function handle(mixed $event): void
    {
        // A legacy queued job carries no ad measurement authorization.
    }
}
