<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Support\Tenancy\AttachmentHostname;
use App\Support\Tenancy\VercelDomainAttachment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AttachVercelDomains extends Command
{
    protected $signature = 'domains:attach-vercel';
    protected $description = 'Reconcile a bounded batch of requested Vercel domain attachments';

    public function handle(VercelDomainAttachment $client): int
    {
        if (! $client->ready()) {
            return self::SUCCESS;
        }
        $table = 'domain_attachment_requests';
        $due = fn () => DB::table($table)->whereIn('status', ['pending', 'awaiting_verification', 'awaiting_dns'])
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', now()));
        foreach ($due()->orderBy('id')->limit(10)->get() as $row) {
            $lease = (string) Str::uuid();
            if (! $due()->where('id', $row->id)->update(['lease_token' => $lease, 'lease_until' => now()->addMinutes(2)])) {
                continue;
            }
            $changes = ['attempts' => min(65535, $row->attempts + 1), 'lease_token' => null, 'lease_until' => null, 'updated_at' => now()];
            try {
                [$status, $records] = ! Environment::query()->whereKey($row->environment_id)->where('is_active', true)->exists()
                    || ! AttachmentHostname::accepts($row->hostname) || AttachmentHostname::belongsToAnotherSpace($row->hostname, (int) $row->environment_id)
                    ? ['conflict', []] : $client->reconcile($row->hostname);
                $changes += ['status' => $status, 'dns_records' => json_encode($records, JSON_THROW_ON_ERROR)];
            } catch (Throwable $e) {
                // Exceptions can contain provider error bodies. Do not log or return them.
                Log::warning('Domain attachment deferred', ['request_id' => $row->id]);
            }
            $changes['next_attempt_at'] = in_array($changes['status'] ?? null, ['conflict', 'attached'], true)
                ? null : now()->addMinutes(min(360, 5 * 2 ** min(7, $row->attempts)));
            DB::table($table)->where('id', $row->id)->where('lease_token', $lease)->update($changes);
        }
        return self::SUCCESS;
    }
}
