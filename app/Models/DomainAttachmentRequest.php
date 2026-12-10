<?php

namespace App\Models;

use App\Support\Tenancy\AttachmentHostname;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

final class DomainAttachmentRequest extends Model
{
    protected $fillable = ['environment_id', 'hostname'];

    protected $attributes = ['status' => 'pending'];

    protected $casts = ['dns_records' => 'array', 'next_attempt_at' => 'datetime', 'lease_until' => 'datetime'];

    /** Reserve only an actual platform subdomain after an onboarding transaction commits. */
    public static function queueManagedOnboarding(Environment $space, bool $subdomain): void
    {
        $host = strtolower(trim((string) $space->primary_domain));
        if (! $subdomain || $space->is_demo || ! $space->is_active
            || ! str_ends_with($host, '.getkursa.space') || ! AttachmentHostname::accepts($host)) {
            return;
        }

        $space->getConnection()->afterCommit(static function () use ($space, $host): void {
            try {
                if (! AttachmentHostname::belongsToAnotherSpace($host, (int) $space->id)) {
                    self::query()->createOrFirst(['hostname' => $host], ['environment_id' => $space->id]);
                }
            } catch (\Throwable) {
                // Scheduling should not undo an already-created training space.
                Log::warning('Managed subdomain request deferred', ['environment_id' => $space->id]);
            }
        });
    }
}
