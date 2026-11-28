<?php

namespace App\Events;

use App\Models\SalesFormSubmission;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class MetaSalesFormCompleted
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public SalesFormSubmission $submission,
        public bool $createdLearnerAccount,
    ) {}
}
